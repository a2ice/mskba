<?php

namespace App\Modules\Invitation\Presentation\Http\Controllers;

use App\Modules\Event\Domain\Enums\EventVisibilityEnum;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Identity\Application\Services\PersonalDataDistributionConsentService;
use App\Modules\Identity\Application\Services\UsernameSuggestionService;
use App\Modules\Identity\Application\DTO\PrivacyConsentDTO;
use App\Modules\Identity\Application\DTO\ProfileDTO;
use App\Modules\Identity\Application\UseCases\RegisterUserHandler;
use App\Modules\Identity\Application\UseCases\AuthHandler;
use App\Modules\Identity\Domain\Enums\UserParticipationRoleEnum;
use App\Modules\Invitation\Presentation\Http\Requests\AttendanceRegisterRequest;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Invitation\Application\Services\EventAttendanceInvitationService;
use App\Modules\Invitation\Application\Services\InvitationLifecycle;
use App\Modules\Invitation\Domain\Models\AccountInvitation;
use App\Modules\Invitation\Presentation\Http\Support\InvitationIntentSession;
use App\Presentation\Theming\ThemeResolver;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class EventAttendanceInvitationController
{
    private const HEADERS = [
        'Cache-Control' => 'private, no-store, max-age=0',
        'Referrer-Policy' => 'no-referrer',
        'X-Robots-Tag' => 'noindex, nofollow, noarchive',
    ];

    public function __construct(
        private readonly EventAttendanceInvitationService $attendance,
        private readonly InvitationIntentSession $intents,
        private readonly InvitationLifecycle $lifecycle,
        private readonly PersonalDataDistributionConsentService $consents,
    ) {}

    public function entry(Request $request, string $token): RedirectResponse
    {
        $this->assertEnabled();
        $this->attendance->findByToken($token);
        if ($request->session()->get('account_invitation_token') !== $token) {
            $this->intents->clear($request);
            $request->session()->forget(['account_invitation_started', 'account_invitation_resume_attempted']);
            if (in_array($request->session()->get('url.intended'), [
                route('account-invitations.continue'), route('attendance-invitations.continue'),
            ], true)) {
                $request->session()->forget('url.intended');
            }
        }
        $request->session()->put('account_invitation_token', $token);

        return $this->continuation();
    }

    public function show(Request $request): Response
    {
        $record = $this->record($request);
        $user = $request->user()?->canonical();
        $addressed = $this->matchesAddress($record, $user);
        $receipt = $record->status === 'completed' && $record->accepted_user_id !== null
            && $user !== null && $this->availableAccount($user)
            && $user->isSameIdentity((int) $record->accepted_user_id);
        $pending = $record->canManageLink() && ! $record->isExpired();
        $event = Event::query()->find($record->scope_id);

        // A bearer link is not authorization to read a private event or profile.
        // Never expose another user's identity, or a private title to a guest.
        $eventTitle = $event !== null && ($pending || $receipt)
            && $addressed && $event->visibility === EventVisibilityEnum::PUBLIC
            ? $event->title : null;

        if ($pending && $addressed) {
            $this->lifecycle->seen($record);
        }

        $ready = $user !== null && $this->availableAccount($user)
            && $user->isConfirmed() && ! $this->consents->requiresSetup($user);
        $autoResume = $pending && $addressed && $ready && ! $request->session()->has('errors')
            && $this->intents->canResumeAttendanceRegistration($request, $record, $user);

        return response()->view('invitations.attendance', [
            'invitation' => $record,
            'eventTitle' => $eventTitle,
            'currentUser' => $user,
            'pending' => $pending,
            'addressed' => $addressed,
            'receipt' => $receipt,
            'intent' => $this->intents->current($request, $record),
            'trustRecording' => (bool) config('features.invitations.event_trust_recording'),
            'formKey' => $this->intents->formKey($record),
            'ready' => $ready,
            'autoResume' => $autoResume,
            'suggestedUsername' => $pending && $user === null && $record->recipient_user_id === null
                && $this->intents->current($request, $record) === 'accept'
                ? app(UsernameSuggestionService::class)->suggest('player') : null,
        ])->withHeaders(self::HEADERS);
    }

    public function begin(Request $request): RedirectResponse
    {
        $record = $this->record($request);
        $this->intents->assertForm($request, $record);
        abort_unless($record->canManageLink() && ! $record->isExpired(), 410);
        $user = $request->user()?->canonical();
        abort_unless($user === null || ($this->availableAccount($user)
            && $this->matchesAddress($record, $user)), 403);
        $this->intents->remember($request, $record, 'accept');

        if ($user === null) {
            $request->session()->put('url.intended', route('attendance-invitations.continue'));
        }

        return $this->continuation();
    }

    public function register(AttendanceRegisterRequest $request, RegisterUserHandler $register, AuthHandler $auth): RedirectResponse
    {
        $record = $this->record($request);
        $data = $request->validated();
        $trust = (bool) config('features.invitations.event_trust_recording');
        // Validate the same invitation revision again under the event/source
        // locks before creating an account; no recipient is reserved yet.
        try {
            $user = DB::transaction(function () use ($record, $request, $register, $data): User {
                $event = Event::query()->lockForUpdate()->findOrFail($record->scope_id);
                $fresh = AccountInvitation::query()->lockForUpdate()->findOrFail($record->id);
                abort_unless($fresh->isEventAttendance() && $fresh->canManageLink()
                    && ! $fresh->isExpired() && $fresh->recipient_user_id === null
                    && (int) $fresh->scope_id === (int) $event->id
                    && hash_equals($fresh->token_hash, $record->token_hash), 410);
                $issuer = User::query()->find($fresh->created_by_user_id);
                abort_unless($issuer !== null && $this->attendance->canIssue($event, $issuer), 403);

                return $register->handle(
                    username: $data['username'],
                    password: $data['password'],
                    participantRole: UserParticipationRoleEnum::PLAYER,
                    profile: new ProfileDTO(firstName: trim($data['first_name'])),
                    privacyConsent: new PrivacyConsentDTO(
                        documentVersion: (string) config('legal.personal_data_consent_version'),
                        acceptedAt: CarbonImmutable::now(),
                        source: 'event_attendance_invitation',
                        ipAddress: $request->ip(),
                        userAgent: $request->userAgent(),
                    ),
                );
            });
        } catch (UniqueConstraintViolationException $exception) {
            if (app(UsernameSuggestionService::class)->isAvailable($data['username'])) {
                throw $exception;
            }
            throw ValidationException::withMessages(['username' => 'Логин уже занят. Выберите другой.'])
                ->redirectTo(route('attendance-invitations.continue'));
        }
        $result = $auth->login($user->username, $data['password'], false);
        abort_if($result->status === 'error', 401);
        $signedIn = $request->user()?->canonical();
        abort_unless($signedIn !== null && $signedIn->isSameIdentity($user), 403);
        $this->intents->rememberAttendanceRegistration($request, $record, $signedIn, $trust);
        $request->session()->forget('url.intended');

        // Ordinary privacy/confirmation steps, with a fixed token-free return.
        return $this->continueAccountSetup($request, $record, $signedIn);
    }

    public function confirmation(Request $request): RedirectResponse
    {
        $record = $this->record($request);
        $this->intents->assertForm($request, $record);
        abort_unless($record->canManageLink() && ! $record->isExpired(), 410);
        abort_unless($this->intents->current($request, $record) === 'accept', 409);
        $user = $request->user()?->canonical();
        abort_unless($user !== null && $this->availableAccount($user)
            && $this->matchesAddress($record, $user), 403);
        return $this->continueAccountSetup($request, $record, $user);
    }

    private function continueAccountSetup(Request $request, AccountInvitation $record, User $user): RedirectResponse
    {
        if ($this->consents->requiresSetup($user)) {
            $request->session()->put('privacy.distribution.return_to', route('attendance-invitations.continue'));
            return redirect()->route(app(ThemeResolver::class)->active() === 'mskba_app'
                ? 'account' : 'account.privacy.distribution')->withHeaders(self::HEADERS);
        }
        if (! $user->isConfirmed()) {
            $this->intents->rememberConfirmation($request, $record, $user);
            return redirect()->route('account.confirmation')->withHeaders(self::HEADERS);
        }

        return $this->continuation();
    }

    public function accept(Request $request): RedirectResponse
    {
        $record = $this->record($request);
        $this->intents->assertForm($request, $record);
        $request->validate(['accept_invitation' => ['accepted']]);
        $user = $request->user()?->canonical();
        abort_unless($user !== null && $this->availableAccount($user)
            && $this->matchesAddress($record, $user), 403);
        if ($record->status !== 'completed') {
            abort_unless($this->intents->current($request, $record) === 'accept', 409);
        }
        if ($request->boolean('automatic') && $record->status !== 'completed') {
            abort_unless($this->intents->canResumeAttendanceRegistration($request, $record, $user), 403);
            // One automatic attempt; a failed domain action must not loop on GET.
            $this->intents->forgetAttendanceRegistration($request);
        }
        if ($record->status !== 'completed' && config('features.invitations.event_trust_recording')) {
            $request->validate(['trust_acknowledged' => ['accepted']]);
        }
        $this->attendance->accept($record, $user, $request->boolean('trust_acknowledged'));
        $this->intents->clear($request);
        if ($request->session()->get('url.intended') === route('attendance-invitations.continue')) {
            $request->session()->forget('url.intended');
        }

        return $this->continuation()->with('status', 'Фактическое участие подтверждено.');
    }

    private function record(Request $request): AccountInvitation
    {
        $this->assertEnabled();

        return $this->attendance->findByToken((string) $request->session()->get('account_invitation_token', ''));
    }

    private function assertEnabled(): void
    {
        abort_unless(config('features.invitations.event_attendance'), 404);
    }

    private function continuation(): RedirectResponse
    {
        return redirect()->route('attendance-invitations.continue')->withHeaders(self::HEADERS);
    }

    private function availableAccount(User $user): bool
    {
        return ! $user->isBlocked() && ! $user->trashed() && ! $user->isAnonymized();
    }

    private function matchesAddress(AccountInvitation $record, ?User $user): bool
    {
        return $record->recipient_user_id === null || ($user !== null
            && $this->availableAccount($user) && $user->isSameIdentity((int) $record->recipient_user_id));
    }
}
