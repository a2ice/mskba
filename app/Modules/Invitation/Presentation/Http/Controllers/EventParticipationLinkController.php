<?php

namespace App\Modules\Invitation\Presentation\Http\Controllers;

use App\Modules\Event\Domain\Models\Event;
use App\Modules\Identity\Application\Services\PersonalDataDistributionConsentService;
use App\Modules\Identity\Application\Services\UsernameSuggestionService;
use App\Modules\Identity\Application\DTO\PrivacyConsentDTO;
use App\Modules\Identity\Application\DTO\ProfileDTO;
use App\Modules\Identity\Application\UseCases\RegisterUserHandler;
use App\Modules\Identity\Application\UseCases\AuthHandler;
use App\Modules\Identity\Domain\Enums\UserParticipationRoleEnum;
use App\Modules\Invitation\Presentation\Http\Requests\ParticipationRegisterRequest;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Identity\Domain\Models\UserConsent;
use App\Modules\Telegram\Application\UseCases\AuthenticateTelegramMiniAppUserHandler;
use App\Modules\Invitation\Application\Services\EventParticipationInvitationService;
use App\Modules\Invitation\Application\Services\InvitationLifecycle;
use App\Modules\Invitation\Application\Services\EventInvitationVisitTracker;
use App\Modules\Invitation\Domain\Models\AccountInvitation;
use App\Modules\Invitation\Presentation\Http\Support\InvitationIntentSession;
use App\Presentation\Theming\ThemeResolver;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class EventParticipationLinkController
{
    private const HEADERS = [
        'Cache-Control' => 'private, no-store, max-age=0',
        'Referrer-Policy' => 'no-referrer',
        'X-Robots-Tag' => 'noindex, nofollow, noarchive',
    ];

    public function __construct(
        private readonly EventParticipationInvitationService $participation,
        private readonly InvitationIntentSession $intents,
        private readonly InvitationLifecycle $lifecycle,
        private readonly PersonalDataDistributionConsentService $consents,
    ) {}

    public function entry(Request $request, string $token): RedirectResponse
    {
        $this->assertEnabled();
        $this->participation->findByToken($token);
        $this->installToken($request, $token);

        return $this->continuation();
    }

    /** Invoked by the signed Mini App entry, not by unverified client metadata. */
    public function installToken(Request $request, string $token): void
    {
        if ($request->session()->get('account_invitation_token') !== $token) {
            $this->intents->clear($request);
            $request->session()->forget(['account_invitation_started', 'account_invitation_resume_attempted', 'telegram_participation_identity']);
            if (in_array($request->session()->get('url.intended'), [
                route('account-invitations.continue'), route('attendance-invitations.continue'), route('event-invitations.continue'),
            ], true)) {
                $request->session()->forget('url.intended');
            }
        }
        $request->session()->put('account_invitation_token', $token);
    }

    public function show(Request $request): Response|RedirectResponse
    {
        $record = $this->record($request);
        $user = $request->user()?->canonical();
        $visitor = $request->session()->get('event_shared_visitor');
        if ($record->event_invitation_link_id !== null && $user !== null && $this->availableAccount($user)
            && is_string($visitor) && $this->matchesAddress($record, $user)) {
            $resumed = $this->participation->resumeSharedAccount($record, $user, hash('sha256', 'guest:'.$visitor));
            if ($resumed->id !== $record->id) {
                if ($record->event_invitation_link_id !== null) {
                    $source = \App\Modules\Invitation\Domain\Models\EventInvitationLink::query()->find($record->event_invitation_link_id);
                    if ($source !== null) {
                        app(EventInvitationVisitTracker::class)->record($request, $source, $user, $resumed, 'existing');
                    }
                }
                if ($resumed->recipient_user_id !== null && $this->matchesAddress($resumed, $user)) {
                    return redirect()->route('account.invitations.show', $resumed->public_id)->withHeaders(self::HEADERS);
                }
                abort_unless($resumed->matchesSourceViewer($user) && is_string($resumed->token_ciphertext), 410);
                $this->installToken($request, $resumed->token_ciphertext);

                return $this->continuation();
            }
            $record = $resumed;
        }
        if ($record->recipient_user_id !== null && $user !== null && $this->availableAccount($user)
            && $this->matchesAddress($record, $user) && $record->status !== 'pending') {

            return redirect()->route('account.invitations.show', $record->public_id)->withHeaders(self::HEADERS);
        }
        $event = $record->matchesSourceViewer($user) ? $this->participation->externalContext($record) : null;
        $pending = $event !== null;
        if ($event?->hasEnded() && $this->intents->current($request, $record) === 'interested') {
            $this->intents->clear($request);
        }
        $ready = $user !== null && $this->availableAccount($user)
            && $user->isConfirmed() && ! $this->consents->requiresSetup($user);
        if ($pending) {
            $this->lifecycle->seen($record);
            app(EventInvitationVisitTracker::class)->child($request, $record, $user);
        }
        $addressed = $record->matchesSourceViewer($user) && ($user === null || $this->matchesAddress($record, $user));

        return response()->view('invitations.participation-link', [
            'invitation' => $record,
            'event' => $event?->load(['venue', 'court', 'games', 'organizerActor.user.profile']),
            'eventTitle' => $event?->title,
            'eventStartsAt' => $event?->starts_at,
            'costTerms' => $event !== null ? $this->participation->participationTerms($event) : null,
            'addressed' => $addressed,
            'currentUser' => $user,
            'pending' => $pending,
            'intent' => $this->intents->current($request, $record),
            'declineReason' => $this->intents->declineReason($request, $record),
            'trustRecording' => (bool) config('features.invitations.event_trust_recording'),
            'formKey' => $this->intents->formKey($record),
            'ready' => $ready,
            'telegramChoiceAvailable' => $user === null && $record->recipient_user_id === null && $this->telegramIdentity($request, $record) !== null,
            'suggestedUsername' => $pending && $user === null && $record->recipient_user_id === null ? app(UsernameSuggestionService::class)->suggest('player') : null,
        ])->withHeaders(self::HEADERS);
    }

    public function begin(Request $request): RedirectResponse
    {
        $record = $this->record($request);
        $this->intents->assertForm($request, $record);
        abort_unless($record->canManageLink() && ! $record->isExpired(), 410);
        $user = $request->user()?->canonical();
        abort_unless($record->matchesSourceViewer($user) && ($user === null || ($this->availableAccount($user)
            && $this->matchesAddress($record, $user))), 403);
        $event = $this->participation->externalContext($record);
        abort_unless($event !== null, 410);
        $data = $request->validate(['decision' => ['required', 'in:accept,decline,interested'], 'decline_reason' => ['nullable', 'string', 'max:300']]);
        abort_if($event->hasEnded() && $data['decision'] === 'interested', 409);
        $this->intents->remember($request, $record, $data['decision'], $data['decline_reason'] ?? null);

        if ($user === null) {
            app(EventInvitationVisitTracker::class)->child($request, $record, null, 'onboarding');
            $request->session()->put('url.intended', route('event-invitations.continue'));
        }

        return $this->continuation();
    }

    /** Deliberate new-account choice, using the original signed Telegram data. */
    public function telegram(Request $request, AuthenticateTelegramMiniAppUserHandler $authenticate): RedirectResponse
    {
        $record = $this->record($request);
        $this->intents->assertForm($request, $record);
        abort_unless(config('features.invitations.mini_app') && $request->user() === null
            && $record->recipient_user_id === null && $record->source_viewer_user_id === null && $record->canManageLink() && ! $record->isExpired()
            && $this->intents->current($request, $record) !== null
            && $this->participation->externalContext($record) !== null, 409);
        $identity = $this->telegramIdentity($request, $record);
        abort_unless($identity !== null, 409, 'Откройте приглашение через Telegram заново.');
        $request->validate(['privacy_consent' => ['accepted']]);
        try {
            $result = $authenticate->handle($identity['init_data']);
        } catch (\InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['telegram' => $exception->getMessage()]);
        }
        $user = $result['user'];
        if ($result['created']) {
            app(EventInvitationVisitTracker::class)->child($request, $record, $user, 'registered');
            DB::transaction(function () use ($user, $request): void {
                $user->forceFill(['personal_data_distribution_required_at' => now()])->save();
                $user->consents()->create([
                    'type' => UserConsent::TYPE_PERSONAL_DATA_PROCESSING,
                    'document_version' => (string) config('legal.personal_data_consent_version'),
                    'accepted_at' => now(), 'source' => 'telegram_event_participation_invitation',
                    'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
                ]);
            });
        }
        $request->session()->forget(['telegram_participation_identity', 'url.intended']);

        return $this->continueAccountSetup($request, $record, $user->refresh());
    }

    private function telegramIdentity(Request $request, AccountInvitation $record): ?array
    {
        $value = $request->session()->get('telegram_participation_identity');

        return config('features.invitations.mini_app') && is_array($value)
            && ($value['expires'] ?? 0) >= now()->timestamp
            && ($value['revision'] ?? null) === $this->intents->formKey($record)
            && is_string($value['init_data'] ?? null) ? $value : null;
    }

    public function register(ParticipationRegisterRequest $request, RegisterUserHandler $register, AuthHandler $auth): RedirectResponse
    {
        $record = $this->record($request);
        $data = $request->validated();
        // Validate the same invitation revision again under the event/source
        // locks before creating an account; no recipient is reserved yet.
        try {
            $user = DB::transaction(function () use ($record, $request, $register, $data): User {
                $event = Event::query()->lockForUpdate()->findOrFail($record->scope_id);
                $fresh = AccountInvitation::query()->lockForUpdate()->findOrFail($record->id);
                abort_unless($fresh->isEventParticipation() && $fresh->canManageLink()
                    && ! $fresh->isExpired() && $fresh->recipient_user_id === null && $fresh->source_viewer_user_id === null
                    && (int) $fresh->scope_id === (int) $event->id
                    && hash_equals($fresh->token_hash, $record->token_hash), 410);
                $issuer = User::query()->find($fresh->created_by_user_id);
                abort_unless($issuer !== null && $this->participation->externalContext($fresh) !== null, 403);

                return $register->handle(
                    username: $data['username'],
                    password: $data['password'],
                    participantRole: UserParticipationRoleEnum::PLAYER,
                    profile: new ProfileDTO(firstName: trim($data['first_name'])),
                    privacyConsent: new PrivacyConsentDTO(
                        documentVersion: (string) config('legal.personal_data_consent_version'),
                        acceptedAt: CarbonImmutable::now(),
                        source: 'event_participation_invitation',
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
                ->redirectTo(route('event-invitations.continue'));
        }
        $result = $auth->login($user->username, $data['password'], false);
        abort_if($result->status === 'error', 401);
        $signedIn = $request->user()?->canonical();
        abort_unless($signedIn !== null && $signedIn->isSameIdentity($user), 403);
        $request->session()->forget('url.intended');
        app(EventInvitationVisitTracker::class)->child($request, $record, $signedIn, 'registered');

        // Ordinary privacy/confirmation steps, with a fixed token-free return.
        return $this->continueAccountSetup($request, $record, $signedIn);
    }

    public function confirmation(Request $request): RedirectResponse
    {
        $record = $this->record($request);
        $this->intents->assertForm($request, $record);
        abort_unless($record->canManageLink() && ! $record->isExpired(), 410);
        abort_unless($this->intents->current($request, $record) !== null, 409);
        $user = $request->user()?->canonical();
        abort_unless($user !== null && $this->availableAccount($user)
            && $this->matchesAddress($record, $user), 403);
        return $this->continueAccountSetup($request, $record, $user);
    }

    private function continueAccountSetup(Request $request, AccountInvitation $record, User $user): RedirectResponse
    {
        $this->intents->rememberConfirmation($request, $record, $user);
        if ($this->consents->requiresSetup($user)) {
            $request->session()->put('privacy.distribution.return_to', route('event-invitations.continue'));
            return redirect()->route(app(ThemeResolver::class)->active() === 'mskba_app'
                ? 'account' : 'account.privacy.distribution')->withHeaders(self::HEADERS);
        }
        if (! $user->isConfirmed()) {
            $this->intents->rememberConfirmation($request, $record, $user);
            return redirect()->route('account.confirmation')->withHeaders(self::HEADERS);
        }

        return $this->continuation();
    }

    public function respond(Request $request): RedirectResponse
    {
        $record = $this->record($request);
        $this->intents->assertForm($request, $record);
        $intent = $this->intents->current($request, $record);
        abort_unless($intent !== null, 409);
        $user = $request->user()?->canonical();
        abort_unless($user !== null && $this->availableAccount($user)
            && $user->isConfirmed() && ! $this->consents->requiresSetup($user)
            && $this->matchesAddress($record, $user), 403);
        $data = $request->validate([
            'confirm_decision' => ['accepted'],
            'decline_reason' => ['nullable', 'string', 'max:300'],
            'cost_acknowledged' => ['nullable', 'boolean'],
            'cost_terms_version' => ['nullable', 'regex:/^[a-f0-9]{64}$/D'],
        ]);
        if ($intent === 'accept' && config('features.invitations.event_trust_recording')) {
            $request->validate(['trust_acknowledged' => ['accepted']]);
        }
        $result = $this->participation->respondExternal(
            (string) $request->session()->get('account_invitation_token'), $user, $intent,
            $request->boolean('trust_acknowledged'),
            $request->boolean('cost_acknowledged') ? ($data['cost_terms_version'] ?? null) : null,
            $intent === 'decline' ? (array_key_exists('decline_reason', $data) ? $data['decline_reason'] : $this->intents->declineReason($request, $record)) : null,
        );
        $this->intents->clear($request);
        $request->session()->forget(['account_invitation_token', 'telegram_participation_identity']);
        if ($request->session()->get('url.intended') === route('event-invitations.continue')) {
            $request->session()->forget('url.intended');
        }

        if ($intent === 'accept' && $result->status === 'completed') {
            $request->session()->flash('event_invitation_success', $result->public_id);
        }

        return redirect()->route('account.invitations.show', $result->public_id)->withHeaders(self::HEADERS);
    }

    private function record(Request $request): AccountInvitation
    {
        $this->assertEnabled();

        return $this->participation->findByToken((string) $request->session()->get('account_invitation_token', ''));
    }

    private function assertEnabled(): void
    {
        abort_unless(config('features.invitations.event_participation'), 404);
    }

    private function continuation(): RedirectResponse
    {
        return redirect()->route('event-invitations.continue')->withHeaders(self::HEADERS);
    }

    private function availableAccount(User $user): bool
    {
        return ! $user->isBlocked() && ! $user->trashed() && ! $user->isAnonymized();
    }

    private function matchesAddress(AccountInvitation $record, ?User $user): bool
    {
        return $record->matchesSourceViewer($user) && ($record->recipient_user_id === null || ($user !== null
            && $this->availableAccount($user) && $user->isSameIdentity((int) $record->recipient_user_id)));
    }
}
