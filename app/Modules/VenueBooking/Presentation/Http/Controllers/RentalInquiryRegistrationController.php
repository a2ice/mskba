<?php

namespace App\Modules\VenueBooking\Presentation\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Contact\Application\DTO\ConfirmContactVerificationDTO;
use App\Modules\Contact\Application\Exceptions\ContactVerificationCooldownException;
use App\Modules\Contact\Application\Exceptions\ContactVerificationDeliveryException;
use App\Modules\Contact\Application\Exceptions\ContactVerificationException;
use App\Modules\Contact\Application\UseCases\ConfirmContactVerificationHandler;
use App\Modules\Contact\Application\UseCases\StartContactVerificationHandler;
use App\Modules\Contact\Domain\Models\Contact;
use App\Modules\Identity\Application\UseCases\AuthHandler;
use App\Modules\Identity\Application\UseCases\UpdatePersonalDataDistributionConsentHandler;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Venue\Domain\Models\Venue;
use App\Modules\VenueBooking\Application\Services\RegisterRentalInquiryCustomer;
use App\Modules\VenueBooking\Presentation\Http\Support\RentalInquiryIntentSession;
use App\Presentation\Theming\ThemeResolver;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\UniqueConstraintViolationException;
use InvalidArgumentException;
use LogicException;

final class RentalInquiryRegistrationController extends Controller
{
    private function draft(Request $request, Venue $venue, string $token): array
    {
        $draft = $request->session()->get(RentalInquiryIntentSession::KEY);
        abort_unless(is_array($draft) && hash_equals($draft['token'], $token)
            && (int) $draft['venue_id'] === (int) $venue->id
            && $draft['expires_at'] >= now()->timestamp && $venue->isPubliclyVisible(), 404);

        $venue->courts()->published()->findOrFail($draft['payload']['venue_court_id']);

        return $draft;
    }

    public function show(Request $request, Venue $venue, string $token): Response|RedirectResponse
    {
        $draft = $this->draft($request, $venue, $token);
        if ($request->user() !== null) {
            return redirect()->route('venues.pre-requests.resume', [$venue->id, $token]);
        }
        abort_if(isset($draft['user_id']), 403);

        return ThemeResolver::page('venues.rental-inquiry-registration', [
            'venue' => $venue, 'token' => $token,
            'payload' => $draft['payload'],
        ])->header('Cache-Control', 'private, no-store');
    }

    public function register(Request $request, Venue $venue, string $token,
        RegisterRentalInquiryCustomer $registration, UpdatePersonalDataDistributionConsentHandler $privacy,
        AuthHandler $auth): RedirectResponse
    {
        $draft = $this->draft($request, $venue, $token);
        abort_if($request->user() !== null || isset($draft['user_id']), 409);
        $data = $request->validate([
            'first_name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', 'confirmed', 'max:255'],
            'privacy_consent' => ['accepted'],
            'private_profile' => ['accepted'],
        ]);

        try {
            $user = DB::transaction(function () use ($data, $request, $registration, $privacy): User {
                $user = $registration->handle($data['first_name'], $data['email'], $data['password'],
                    true, $request->ip(), $request->userAgent());
                // Explicit choice to keep data private; no distribution consent
                // is fabricated and the standard privacy handler owns the settings.
                $privacy->handle($user, [], null);
                return $user->refresh();
            }, 3);
        } catch (InvalidArgumentException $exception) {
            return back()->withInput($request->only('first_name', 'email'))
                ->with('error', $exception->getMessage().' Если аккаунт уже существует, войдите в него.');
        } catch (UniqueConstraintViolationException $exception) {
            return back()->withInput($request->only('first_name', 'email'))
                ->with('error', 'Не удалось создать аккаунт. Войдите в существующий аккаунт или повторите попытку.');
        }

        $auth->login($user->username, $data['password'], false);
        $signedIn = $request->user()?->canonical();
        if ($signedIn === null || ! $signedIn->isSameIdentity($user)) {
            return redirect()->route('login')->with('status', 'Аккаунт создан. Войдите для подтверждения email.');
        }
        app(RentalInquiryIntentSession::class)->bind($request, $signedIn, $draft);
        $request->session()->forget('url.intended');

        return redirect()->route('venues.pre-requests.resume', [$venue->id, $token])
            ->with('status', 'Аккаунт создан. Подтвердите email, чтобы отправить сохранённый вопрос.');
    }

    private function contact(Request $request, Venue $venue, string $token): Contact
    {
        $draft = $this->draft($request, $venue, $token);
        $user = $request->user()?->canonical();
        abort_unless($user !== null && (int) ($draft['user_id'] ?? 0) === (int) $user->id
            && ! $user->isBlocked() && ! $user->trashed() && ! $user->isAnonymized(), 403);
        abort_unless($user->registration_channel === \App\Modules\Identity\Domain\Enums\UserRegistrationChannelEnum::SITE_CONTACT_FIRST
            && $user->consents()->where('type', \App\Modules\Identity\Domain\Models\UserConsent::TYPE_PERSONAL_DATA_PROCESSING)
                ->where('source', RegisterRentalInquiryCustomer::CONSENT_SOURCE)->whereNull('revoked_at')->exists(), 403);
        $contact = $user->primaryEmail();
        abort_unless($contact !== null && ! $contact->hasBeenVerified(), 409);

        return $contact;
    }

    public function sendCode(Request $request, Venue $venue, string $token, StartContactVerificationHandler $start): RedirectResponse
    {
        $contact = $this->contact($request, $venue, $token);
        $resume = redirect()->route('venues.pre-requests.resume', [$venue->id, $token]);
        try {
            $start->handle($contact);
        } catch (ContactVerificationCooldownException|ContactVerificationDeliveryException|LogicException $exception) {
            return $resume->with('error', $exception->getMessage());
        }

        return $resume->with('status', 'Код подтверждения отправлен.');
    }

    public function confirmCode(Request $request, Venue $venue, string $token, ConfirmContactVerificationHandler $confirm): RedirectResponse
    {
        $contact = $this->contact($request, $venue, $token);
        $data = $request->validate(['code' => ['required', 'string', 'regex:/^[0-9]{6}$/D']]);
        $resume = redirect()->route('venues.pre-requests.resume', [$venue->id, $token]);
        try {
            $confirm->handle($contact, new ConfirmContactVerificationDTO($data['code']));
        } catch (ContactVerificationException|LogicException $exception) {
            return $resume->with('error', $exception->getMessage());
        }

        return $resume->with('status', 'Email подтверждён.');
    }
}
