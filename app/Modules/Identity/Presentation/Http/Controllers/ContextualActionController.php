<?php

namespace App\Modules\Identity\Presentation\Http\Controllers;

use App\Modules\Contact\Application\Exceptions\ContactVerificationDeliveryException;
use App\Modules\Contact\Application\Exceptions\ContactVerificationException;
use App\Modules\Event\Application\Services\EventContextualAction;
use App\Modules\Identity\Application\Services\ContextualActionIntents;
use App\Modules\Identity\Application\Services\ContextualContactRegistration;
use App\Modules\Identity\Application\Services\ContextualWelcome;
use App\Modules\Identity\Application\Services\CredentialAuthenticationService;
use App\Modules\Identity\Application\Services\PersonalDataDistributionConsentService;
use App\Modules\Social\Application\Exceptions\SocialActionRateLimitException;
use App\Presentation\Theming\ThemeResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use LogicException;

final class ContextualActionController
{
    private const HEADERS = [
        'Cache-Control' => 'private, no-store, max-age=0',
        'Referrer-Policy' => 'no-referrer',
        'X-Robots-Tag' => 'noindex, nofollow, noarchive',
    ];

    public function __construct(
        private readonly ContextualActionIntents $intents,
        private readonly ContextualContactRegistration $registration,
        private readonly ContextualWelcome $welcome,
        private readonly EventContextualAction $events,
    ) {}

    public function stageEvent(Request $request, string $event): JsonResponse|RedirectResponse
    {
        $data = $request->validate([
            'client_request_id' => ['nullable', 'uuid'],
            'kind' => ['required', Rule::in([EventContextualAction::RSVP, EventContextualAction::QUESTION])],
            'court_visit' => ['nullable','uuid','prohibited_unless:kind,event_rsvp'],
            'status' => ['required_if:kind,event_rsvp', 'prohibited_unless:kind,event_rsvp', 'nullable', Rule::in(['confirmed','tentative','left'])],
            'body' => ['required_if:kind,event_question', 'prohibited_unless:kind,event_question', 'nullable', 'string', 'max:200'],
        ]);
        $target = $this->events->target($event, $data['kind']);
        $user = $request->user()?->canonical();
        abort_if($user !== null && ($user->isBlocked() || $user->trashed() || $user->isAnonymized()), 403);
        $payload = $data['kind'] === EventContextualAction::RSVP ? ['status' => $data['status']] : ['body' => trim($data['body'])];
        $row = $this->intents->stage($request, $data['kind'], $target->id, $payload, $data['client_request_id'] ?? null);
        if (isset($data['court_visit'])) {
            $request->session()->put('court_rsvp.'.$row->public_id, $data['court_visit']);
        }
        $url = route('contextual.show', $row->public_id);
        return $request->expectsJson()
            ? response()->json(['url' => $url], 201)->withHeaders(self::HEADERS)
            : redirect()->to($url)->withHeaders(self::HEADERS);
    }

    public function show(Request $request, string $intent): Response|RedirectResponse
    {
        $row = $this->intents->read($request, $intent);
        $event = $this->events->event($row);
        $user = $request->user()?->canonical();
        abort_if($user !== null && ($user->isBlocked() || $user->trashed() || $user->isAnonymized()), 403);
        $step = $request->query('step');
        if ($row->completed_at !== null) {
            $step = 'done';
        } elseif ($user !== null) {
            if (app(PersonalDataDistributionConsentService::class)->requiresSetup($user)) {
                $request->session()->put('privacy.distribution.return_to', route('contextual.show', $intent));
                return redirect()->route('account.privacy.distribution')->withHeaders(self::HEADERS);
            }
            $step = $this->intents->ready($user) ? 'ready' : ($step === 'review' ? 'review' : ($step === 'code' && $row->contact_id !== null
                && $user->identityContactsQuery()->whereKey($row->contact_id)->exists() ? 'code' : 'verify'));
        } else {
            $step = in_array($step, ['choice','login','signup','code'], true) ? $step : 'choice';
            if ($step === 'code' && ($row->contact_id === null || ! is_array($row->signup))) {
                $step = 'signup';
            }
        }
        // Render only the original safe context, never a private event that
        // ceased to be public while the guest was completing onboarding.
        if ($row->completed_at === null) {
            $this->events->target($event->routeIdentifier(), $row->kind);
        }
        $email = $row->signup['email'] ?? null;
        if ($user !== null && $row->contact_id !== null) {
            $email = $user->identityContactsQuery()->whereKey($row->contact_id)->value('value');
        }
        return ThemeResolver::page('auth.contextual-action', [
            'intent' => $row, 'step' => $step, 'email' => $email, 'signedIn' => $user,
            'contextTitle' => app(\App\Modules\Social\Application\Services\SocialWallService::class)->canViewEvent($event, $user)
                ? $event->title : 'Мероприятие',
            'contextMessage' => $row->kind === EventContextualAction::QUESTION ? ($row->payload['body'] ?? null) : null,
            'contextNotice' => $row->kind === EventContextualAction::QUESTION ? 'Вопрос будет опубликован в обсуждении мероприятия после подтверждения контакта.' : null,
            'successTitle' => $row->kind === EventContextualAction::QUESTION ? 'Сообщение отправлено!' : 'Ответ сохранён!',
            'returnLabel' => 'Вернуться к мероприятию',
            'actionLabel' => $row->kind === EventContextualAction::QUESTION ? 'Отправить вопрос в обсуждение' : match ($row->payload['status'] ?? '') {
                'confirmed' => 'Пойду', 'tentative' => 'Подумаю', 'left' => 'Не пойду', default => 'Ответ на участие',
            },
            'returnUrl' => route('events.show', $event->routeIdentifier()).($row->kind === EventContextualAction::QUESTION ? '#event-discussion' : ''),
        ])->withHeaders(self::HEADERS);
    }

    public function start(Request $request, string $intent): RedirectResponse
    {
        $user = $request->user()?->canonical();
        $row = $this->intents->read($request, $intent);
        abort_if($row->completed_at !== null, 409);
        $data = $request->validate([
            'first_name' => [$user === null ? 'required' : 'nullable', 'string', 'max:255'],
            'email' => ['required', 'email', 'string', 'max:255'],
            'privacy_consent' => [$user === null ? 'accepted' : 'nullable'],
            'private_profile' => [$user === null ? 'accepted' : 'nullable'],
        ]);
        $key = 'contextual-email:'.hash_hmac('sha256', mb_strtolower(trim($data['email'])), (string) config('app.key'));
        $back = redirect()->route('contextual.show', ['intent' => $intent, 'step' => $user === null ? 'signup' : 'verify']);
        try {
            if (RateLimiter::tooManyAttempts($key, 5)) {
                return $back->withInput($request->only('first_name','email','privacy_consent','private_profile'))->with('error', 'Слишком много запросов кода. Попробуйте позже.');
            }
            RateLimiter::hit($key, 3600);
            $sent = DB::transaction(function () use ($request, $intent, $data, $user): bool {
                $row = $this->intents->read($request, $intent, true);
                abort_if($row->completed_at !== null, 409);
                if ($user === null) {
                    return $this->registration->startSignup($row, $data['first_name'], $data['email'], $request->ip(), $request->userAgent());
                }
                abort_if($user->isBlocked() || $user->trashed() || $user->isAnonymized(), 403);
                return $this->registration->startExisting($row, $user, $data['email']);
            }, 3);
        } catch (ContactVerificationDeliveryException|InvalidArgumentException|LogicException $exception) {
            return $back->withInput($request->only('first_name','email','privacy_consent','private_profile'))->with('error', $exception->getMessage());
        }
        return redirect()->route('contextual.show', ['intent' => $intent, 'step' => 'code'])
            ->with('status', $sent ? 'Код отправлен на email.' : 'Используй ранее отправленный код, если он ещё действует.');
    }

    public function verify(Request $request, string $intent): RedirectResponse
    {
        $data = $request->validate(['code' => ['required','string','regex:/^[0-9]{6}$/D']]);
        try {
            $result = DB::transaction(function () use ($request, $intent, $data) {
                $row = $this->intents->read($request, $intent, true);
                try {
                    return $this->registration->confirmCode($row, $request->user(), $data['code']);
                } catch (ContactVerificationException $exception) {
                    // Preserve attempt count and invalidation on a wrong code.
                    return $exception;
                }
            }, 3);
        } catch (InvalidArgumentException|LogicException $exception) {
            return redirect()->route('contextual.show', ['intent' => $intent, 'step' => 'code'])->with('error', $exception->getMessage());
        }
        if ($result instanceof ContactVerificationException) {
            return redirect()->route('contextual.show', ['intent' => $intent, 'step' => 'code'])->with('error', $result->getMessage());
        }
        if ($result === null) {
            return redirect()->route('contextual.show', ['intent' => $intent, 'step' => 'login'])
                ->with('status', 'Этот подтверждённый контакт уже связан с аккаунтом. Войди в него — исходное действие сохранено.');
        }
        if ($request->user() === null) {
            Auth::login($result, false);
            $request->session()->regenerate();
            app(CredentialAuthenticationService::class)->recordFirstLogin($result);
        }
        // Even if the event fills up later, a newly verified account must
        // receive access instructions. This message never claims the action succeeded.
        $row = $this->intents->read($request, $intent);
        $delivered = $this->welcome->deliver($row, $result);
        return redirect()->route('contextual.show', $intent)->with('status', $delivered
            ? 'Контакт подтверждён.' : 'Контакт подтверждён. Письмо не отправлено; пароль можно установить в настройках аккаунта.');
    }

    public function complete(Request $request, string $intent): RedirectResponse
    {
        try {
            $row = $this->intents->execute($request, $intent, fn ($row, $user) => $this->events->execute($row, $user));
        } catch (InvalidArgumentException|SocialActionRateLimitException $exception) {
            return redirect()->route('contextual.show', ['intent' => $intent, 'retry' => 1])->with('error', $exception->getMessage());
        }
        if ($visit = $request->session()->pull('court_rsvp.'.$row->public_id)) {
            rescue(fn () => app(\App\Modules\Venue\Application\Services\CourtVisits::class)
                ->confirmedResponse($request, $visit, $row->target_id, $row->payload['status']));
        }
        $this->welcome->deliver($row, $request->user());
        return redirect()->route('contextual.show', $intent)->withHeaders(self::HEADERS);
    }

    public function cancel(Request $request, string $intent): RedirectResponse
    {
        $row = $this->intents->read($request, $intent);
        $event = $this->events->event($row);
        $this->intents->cancel($request, $intent);
        return redirect()->route('events.show', $event->routeIdentifier())->withHeaders(self::HEADERS);
    }
}
