<?php

namespace App\Modules\Invitation\Application\Services;

use App\Modules\Event\Application\Services\EventIdentityParticipationService;
use App\Modules\Event\Application\Services\GameAdmissionService;
use App\Modules\Event\Application\Services\EventManagementAccess;
use App\Modules\Event\Application\UseCases\JoinEventHandler;
use App\Modules\Event\Domain\Enums\EventParticipantStatusEnum;
use App\Modules\Event\Domain\Enums\EventResponsibilityPermissionEnum;
use App\Modules\Event\Domain\Enums\EventStatusEnum;
use App\Modules\Event\Domain\Enums\EventTypeEnum;
use App\Modules\Event\Domain\Enums\GameAdmissionStatusEnum;
use App\Modules\Event\Domain\Enums\GameRecruitmentModeEnum;
use App\Modules\Event\Domain\Enums\GameStatusEnum;
use App\Modules\Event\Domain\Enums\GameRosterStatusEnum;
use App\Modules\Event\Domain\Models\Game;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Event\Domain\Events\EventChanged;
use App\Modules\Identity\Application\Services\CurrentActorResolver;
use App\Modules\Identity\Application\Services\PersonalDataDistributionConsentService;
use App\Modules\Identity\Application\Services\UserPrivacyAccessService;
use App\Modules\Identity\Application\Services\UserTrustConnectionLifecycle;
use App\Modules\Identity\Domain\Enums\UserPrivacySettingTypeEnum;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Invitation\Domain\Models\AccountInvitation;
use App\Modules\Invitation\Domain\Models\EventInvitationLink;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/** Addressed ordinary event invitation; the RSVP handler remains the domain writer. */
final class EventParticipationInvitationService
{
    public function __construct(
        private readonly InvitationLifecycle $lifecycle,
        private readonly EventManagementAccess $access,
        private readonly CurrentActorResolver $actors,
        private readonly EventIdentityParticipationService $participants,
        private readonly UserPrivacyAccessService $privacy,
        private readonly PersonalDataDistributionConsentService $consents,
        private readonly JoinEventHandler $join,
        private readonly UserTrustConnectionLifecycle $trust,
        private readonly GameAdmissionService $gameAdmissions,
    ) {}

    /** Read-only entry point; issue() repeats all checks under locks. */
    public function canIssue(Event $event, ?User $issuer): bool
    {
        $issuer = $issuer?->canonical();
        if (! config('features.invitations.event_participation') || ! $this->eligible($event)
            || $issuer === null || ! $issuer->isConfirmed() || $issuer->isBlocked()
            || $issuer->trashed() || $issuer->isAnonymized()) {
            return false;
        }

        return $issuer->system_role === \App\Modules\Identity\Domain\Enums\UserSystemRoleEnum::SUPERADMIN
            || app(\App\Modules\Contract\Application\Services\EntityContractManager::class)
                ->allows($issuer, \App\Modules\Contract\Domain\Enums\ContractMembershipScopeTypeEnum::EVENT,
                    $event->id, EventResponsibilityPermissionEnum::MANAGE_PARTICIPANTS->value);
    }

    /** A participant's invitation capability is deliberately not a contract permission. */
    private function participantMayInvite(Event $event, ?User $issuer): bool
    {
        $issuer = $issuer?->canonical();
        if (! config('features.invitations.event_participation') || ! $this->eligible($event)
            || $this->standaloneGame($event) !== null
            || $issuer === null || ! $issuer->isConfirmed() || $issuer->isBlocked()
            || $issuer->trashed() || $issuer->isAnonymized() || $this->consents->requiresSetup($issuer)) {
            return false;
        }
        $allowed = match ($event->participant_invitation_policy ?? 'auto') {
            'allow' => true,
            'deny' => false,
            default => in_array($event->status, [EventStatusEnum::PUBLISHED, EventStatusEnum::COMPLETED], true)
                && $event->visibility === \App\Modules\Event\Domain\Enums\EventVisibilityEnum::PUBLIC,
        };
        if (! $allowed) {
            return false;
        }
        $participant = $this->participants->effectiveParticipant($event, $issuer);
        if ($participant?->status !== EventParticipantStatusEnum::CONFIRMED
            || $participant->confirmation_version !== $event->participation_confirmation_version
            || ! $participant->hasPlayerRole()) {
            return false;
        }
        $owner = $event->organizerActor?->user?->canonical();
        if ($owner === null || ! $owner->isConfirmed() || $owner->isBlocked() || $owner->trashed() || $owner->isAnonymized()) {
            return false;
        }

        return $owner->isSameIdentity($issuer)
            || (($pair = $this->trust->inspect($owner, $issuer)) !== null && ! $pair->hasBlock);
    }

    public function canInviteFriend(Event $event, ?User $issuer): bool
    {
        return $this->participantMayInvite($event, $issuer)
            && ($event->hasEnded() || $event->max_participants === null || $this->participants->confirmedIdentityCount($event) < $event->max_participants);
    }

    public function canSend(Event $event, ?User $issuer): bool
    {
        return $this->canIssue($event, $issuer) || $this->participantMayInvite($event, $issuer);
    }

    public function canOpenInvitationWorkspace(Event $event, ?User $issuer): bool
    {
        return $this->canIssue($event, $issuer) || $this->canInviteFriend($event, $issuer);
    }

    /** @return array{AccountInvitation,string} */
    public function issue(Event $event, User $issuer, ?User $recipient = null, int $days = 7,
        string $expiryUnit = 'days', ?EventInvitationLink $source = null, ?string $visitorHash = null,
        ?User $sourceViewer = null, ?string $guestHash = null): array
    {
        $this->assertEnabled();
        $expiry = $this->resolveExpiry($expiryUnit, $days);
        abort_if($source !== null && ($recipient !== null || ! is_string($visitorHash) || ! preg_match('/^[a-f0-9]{64}$/D', $visitorHash)), 422);
        $token = bin2hex(random_bytes(32));

        $record = DB::transaction(function () use ($event, $issuer, $recipient, $expiry, $source, $visitorHash, $sourceViewer, $guestHash, $token): AccountInvitation {
            $owner = $event->organizerActor()->with('user')->first()?->user;
            abort_unless($owner !== null, 409);
            if ($sourceViewer !== null) {
                abort_unless($source !== null && $recipient === null, 422);
                [$issuer, $owner, $sourceViewer] = $this->lockUsers($issuer, $owner, $sourceViewer);
            } elseif ($recipient === null) {
                [$issuer, $owner] = $this->lockUsers($issuer, $owner);
            } else {
                [$issuer, $recipient, $owner] = $this->lockUsers($issuer, $recipient, $owner);
            }
            $event = Event::query()->lockForUpdate()->findOrFail($event->id);
            $this->assertContext($event);
            $this->assertIssuer($event, $issuer, $owner);
            $standalone = $this->standaloneGame($event);
            if ($source !== null) {
                $source = EventInvitationLink::query()->lockForUpdate()->findOrFail($source->id);
                abort_unless($source->isActive() && (int) $source->event_id === (int) $event->id
                    && $issuer->isSameIdentity((int) $source->created_by_user_id)
                    && $owner->isSameIdentity((int) $source->organizer_user_id), 410);
                if ($sourceViewer !== null) {
                    $this->assertPair($issuer, $sourceViewer, $owner);
                    $previous = $this->findSharedViewerChild($source, $sourceViewer, $guestHash);
                    if ($previous !== null) {
                        return $previous;
                    }
                }
                $previous = $source->invitations()->where('source_visitor_hash', $visitorHash)->lockForUpdate()->first();
                if ($previous !== null) {
                    abort_unless($previous->matchesSourceViewer($sourceViewer), 403);
                    return $previous;
                }
                $expiry = $source->expires_at;
            }
            abort_unless($this->canIssue($event, $issuer) || $this->canInviteFriend($event, $issuer), 409);
            if ($recipient !== null) {
                $this->assertPair($issuer, $recipient, $owner);
                $this->assertPrivacy($recipient, $issuer, true);
                abort_if($this->confirmed($event, $recipient), 409);
                abort_if(AccountInvitation::query()->eventParticipation()
                    ->where('scope_id', $event->id)->whereIn('recipient_user_id', $recipient->identityIds())
                    ->where('status', 'pending')->unexpired()->exists(), 409);
                if ($standalone !== null && ! $event->hasEnded()) {
                    abort_if($standalone->admissions()->whereIn('user_id', $recipient->identityIds())
                        ->whereIn('status', ['pending', 'accepted'])->exists(), 409, 'У игрока уже есть действующий игровой допуск.');
                }
            }
            $expires = $expiry;
            if ($standalone !== null && $event->starts_at !== null && ! $event->hasEnded()) {
                $expires = $expires === null ? $event->starts_at : $expires->min($event->starts_at);
            }
            abort_if($expires !== null && $expires->lessThanOrEqualTo(now()), 410);
            $record = AccountInvitation::query()->create([
                'public_id' => (string) Str::uuid(), 'token_hash' => hash('sha256', $token),
                'token_ciphertext' => $recipient === null ? $token : null,
                'event_invitation_link_id' => $source?->id, 'source_visitor_hash' => $visitorHash,
                'source_viewer_user_id' => $sourceViewer?->id,
                'category' => 'user', 'purpose' => 'event_participation', 'scope_type' => 'event',
                'scope_id' => $event->id, 'recipient_mode' => $recipient === null ? 'single_use_link' : 'canonical_user', 'recipient_user_id' => $recipient?->id,
                'contact_type' => null, 'contact_value' => null, 'role' => null,
                'title' => 'Приглашение на мероприятие', 'status' => 'pending', 'progress' => 'created',
                'created_by_user_id' => $issuer->id, 'expires_at' => $expires,
            ]);
            $this->lifecycle->event($record, 'created', ['issuer_id' => $issuer->id, 'organizer_user_id' => $owner->id,
                'standalone_game_id' => $standalone?->id, 'recipient_mode' => $record->recipient_mode,
                'issuer_mode' => $this->canIssue($event, $issuer) ? 'manager' : 'participant']);
            if ($recipient === null) {
                return $record;
            }
            // The notification and invitation are committed together; no raw
            // token, private profile or external delivery is stored in the notice.
            $notification = app(\App\Modules\Notification\Application\UseCases\CreateUserNotificationHandler::class)
                ->handle(new \App\Modules\Notification\Application\DTO\CreateUserNotificationDTO(
                    userId: (int) $recipient->id,
                    type: \App\Modules\Notification\Domain\Enums\UserNotificationTypeEnum::SYSTEM,
                    title: 'Приглашение на мероприятие',
                    body: 'Вам поступило персональное приглашение. Откройте его, чтобы принять решение.',
                    actionUrl: route('account.invitations.show', $record->public_id, absolute: false),
                    actionText: 'Открыть приглашение',
                    payload: ['source' => 'event.participation.invitation.created', 'invitation_id' => $record->id,
                        'delivery_channels' => ['in_app']],
                ), true);
            $record->forceFill(['sent_at' => now(), 'progress' => 'sent'])->save();
            $this->lifecycle->event($record, 'sent', ['channel' => 'in_app', 'notification_id' => $notification->id]);


            return $record;
        }, 3);

        return [$record, $record->token_ciphertext ?? $token];
    }

    private function resolveExpiry(string $unit, int $amount): ?CarbonInterface
    {
        return match ($unit) {
            'until_closed' => null,
            'hours' => $amount >= 1 && $amount <= 720 ? now()->addHours($amount)
                : throw ValidationException::withMessages(['days' => 'Срок приглашения от 1 до 720 часов.']),
            'days' => $amount >= 1 && $amount <= 30 ? now()->addDays($amount)
                : throw ValidationException::withMessages(['days' => 'Срок приглашения от 1 до 30 дней.']),
            default => throw ValidationException::withMessages(['expiry_unit' => 'Недопустимый срок действия.']),
        };
    }

    public function createSharedLink(Event $event, User $issuer, string $unit, int $amount): EventInvitationLink
    {
        $this->assertEnabled();
        $expiry = $this->resolveExpiry($unit, $amount);
        $owner = $event->organizerActor()->with('user')->first()?->user;
        abort_unless($owner !== null, 409);
        return DB::transaction(function () use ($event, $issuer, $owner, $expiry): EventInvitationLink {
            [$issuer, $owner] = $this->lockUsers($issuer, $owner);
            $event = Event::query()->lockForUpdate()->findOrFail($event->id);
            $this->assertContext($event);
            $this->assertIssuer($event, $issuer, $owner);
            abort_unless($this->canOpenInvitationWorkspace($event, $issuer), 409);
            $token = bin2hex(random_bytes(32));
            $standalone = $this->standaloneGame($event);
            $deadline = $standalone !== null && ! $event->hasEnded() ? $event->starts_at : null;
            $expires = $deadline === null ? $expiry : ($expiry === null ? $deadline : $expiry->min($deadline));

            $source = EventInvitationLink::query()->create([
                'event_id' => $event->id, 'created_by_user_id' => $issuer->id, 'organizer_user_id' => $owner->id,
                'token_hash' => hash('sha256', $token), 'token_ciphertext' => $token, 'expires_at' => $expires,
            ]);
            app(EventInvitationHistoryInvalidator::class)->changed((int) $event->id, (int) $issuer->id);

            return $source;
        }, 3);
    }

    public function sharedContext(EventInvitationLink $source): ?Event
    {
        if (! $source->isActive()) {
            return null;
        }
        $event = Event::query()->find($source->event_id);
        $issuer = User::query()->find($source->created_by_user_id);
        $owner = $event?->organizerActor?->user?->canonical();

        return $event !== null && $issuer !== null && $owner !== null
            && $owner->isSameIdentity((int) $source->organizer_user_id) && $owner->isConfirmed()
            && ! $owner->isBlocked() && ! $owner->isAnonymized()
            && $this->canSend($event, $issuer) ? $event : null;
    }

    public function sharedViewerContext(EventInvitationLink $source, ?User $viewer): ?Event
    {
        $event = $this->sharedContext($source);
        if ($event === null || $viewer === null) {
            return $event;
        }
        $viewer = $viewer->canonical();
        if ($viewer->isBlocked() || $viewer->trashed() || $viewer->isAnonymized()) {
            return null;
        }
        if ($viewer->isSameIdentity((int) $source->organizer_user_id)
            || $viewer->isSameIdentity((int) $source->created_by_user_id)) {
            return $event;
        }
        $issuer = User::query()->find($source->created_by_user_id)?->canonical();
        $owner = $event->organizerActor?->user?->canonical();
        if ($issuer === null || $owner === null) {
            return null;
        }
        try {
            $this->assertPair($issuer, $viewer, $owner);
        } catch (HttpExceptionInterface) {
            return null;
        }

        return $event;
    }

    /** Explicit POST only. The session visitor hash is server-generated, never supplied by a client. */
    public function openSharedLink(EventInvitationLink $source, string $visitorHash, ?User $viewer = null, ?string $guestHash = null): array
    {
        $event = $this->sharedViewerContext($source, $viewer);
        abort_unless($event !== null, 410);
        $issuer = User::query()->findOrFail($source->created_by_user_id);

        return $this->issue($event, $issuer, source: $source, visitorHash: $visitorHash,
            sourceViewer: $viewer, guestHash: $guestHash);
    }

    /** Find a previously started child without allocating another invitation. */
    public function sharedAccountChild(EventInvitationLink $source, User $viewer): ?AccountInvitation
    {
        return $source->invitations()->where(function ($query) use ($viewer): void {
            $query->whereIn('source_viewer_user_id', $viewer->identityIds())
                ->orWhereIn('recipient_user_id', $viewer->identityIds());
        })->orderByRaw("CASE WHEN status = 'completed' THEN 0 WHEN status = 'pending' THEN 1 ELSE 2 END")
            ->latest('id')->first();
    }

    /**
     * Caller holds user/event/source locks. Only a guest child from the current
     * session (or a previous account child) may be associated. The recipient
     * remains null until the existing explicit decision path.
     */
    private function findSharedViewerChild(EventInvitationLink $source, User $viewer, ?string $guestHash): ?AccountInvitation
    {
        $account = $this->sharedAccountChild($source, $viewer);
        $guest = $guestHash === null ? null : $source->invitations()
            ->where('source_visitor_hash', $guestHash)->lockForUpdate()->first();
        if ($guest !== null && (! $guest->matchesSourceViewer($viewer)
            || ($guest->recipient_user_id !== null && ! $viewer->isSameIdentity((int) $guest->recipient_user_id)))) {
            $guest = null;
        }
        // Preserve the established account record across devices. Do not silently
        // change an accepted or declined result; supersede only an unclaimed duplicate.
        if ($account !== null && $guest !== null && $account->id !== $guest->id
            && $guest->recipient_user_id === null && $guest->source_viewer_user_id === null
            && $guest->canManageLink() && ! $guest->isExpired()) {
            $guest->forceFill(['status' => 'revoked', 'revoked_at' => now()])->save();
            $this->lifecycle->event($guest, 'revoked', ['reason' => 'shared_visitor_merged', 'replacement_invitation_id' => $account->id]);
        }
        $record = $account ?? $guest;
        if ($record !== null && $record->source_viewer_user_id === null) {
            $record->forceFill(['source_viewer_user_id' => $viewer->id])->save();
            $this->lifecycle->event($record, 'shared_viewer_identified', ['viewer_user_id' => $viewer->id]);
        }

        return $record;
    }

    /** Continue the current browser's guest invitation after successful authentication. */
    public function resumeSharedAccount(AccountInvitation $invitation, User $viewer, string $guestHash): AccountInvitation
    {
        if ($invitation->event_invitation_link_id === null || $invitation->source_viewer_user_id !== null
            || $invitation->source_visitor_hash !== $guestHash || $invitation->recipient_user_id !== null
            || ! $viewer->isConfirmed() || ! $invitation->canManageLink() || $invitation->isExpired()) {
            return $invitation;
        }

        return DB::transaction(function () use ($invitation, $viewer, $guestHash): AccountInvitation {
            $issuer = User::query()->findOrFail($invitation->created_by_user_id);
            $event = Event::query()->findOrFail($invitation->scope_id);
            $owner = $event->organizerActor?->user;
            abort_unless($owner !== null, 410);
            [$issuer, $owner, $viewer] = $this->lockUsers($issuer, $owner, $viewer);
            $event = Event::query()->lockForUpdate()->findOrFail($event->id);
            $source = EventInvitationLink::query()->lockForUpdate()->findOrFail($invitation->event_invitation_link_id);
            $fresh = $this->lockInvitation($invitation, $event);
            if (! $source->isActive() || $event->isClosed() || $this->sharedViewerContext($source, $viewer) === null
                || ! $fresh->canManageLink() || $fresh->isExpired() || ! $fresh->matchesSourceViewer($viewer)
                || ($fresh->recipient_user_id !== null && ! $viewer->isSameIdentity((int) $fresh->recipient_user_id))) {
                return $fresh;
            }

            $existing = $this->pendingReconfirmationInvitation($event, $viewer);
            if ($existing === null) {
                $addressed = AccountInvitation::query()->eventParticipation()->where('scope_id', $event->id)
                    ->whereIn('recipient_user_id', $viewer->identityIds())->where('status', 'pending')->unexpired()->latest('id')->first();
                if ($addressed !== null && $this->preview($addressed, $viewer) !== null) {
                    $existing = $addressed;
                }
            }
            if ($existing !== null && $fresh->id !== $existing->id && $fresh->recipient_user_id === null
                && $fresh->source_viewer_user_id === null) {
                $fresh->forceFill(['status' => 'revoked', 'revoked_at' => now()])->save();
                $this->lifecycle->event($fresh, 'revoked', ['reason' => 'existing_invitation_resumed', 'replacement_invitation_id' => $existing->id]);

                return $existing;
            }

            return $this->findSharedViewerChild($source, $viewer, $guestHash) ?? $fresh;
        }, 3);
    }

    public function revokeSharedLink(EventInvitationLink $source, User $issuer): void
    {
        DB::transaction(function () use ($source, $issuer): void {
            [$issuer] = $this->lockUsers($issuer);
            $event = Event::query()->lockForUpdate()->findOrFail($source->event_id);
            $source = EventInvitationLink::query()->lockForUpdate()->findOrFail($source->id);
            abort_unless($issuer->isSameIdentity((int) $source->created_by_user_id) || $this->canIssue($event, $issuer), 403);
            if ($source->revoked_at !== null) {
                return;
            }
            $source->forceFill(['revoked_at' => now()])->save();
            app(EventInvitationHistoryInvalidator::class)->changed((int) $event->id, (int) $source->created_by_user_id);
            $source->invitations()->where('status', 'pending')->whereNull('accepted_user_id')->unexpired()
                ->orderBy('id')->lockForUpdate()->chunkById(100, function ($records) use ($issuer): void {
                    foreach ($records as $record) {
                        $record->forceFill(['status' => 'revoked', 'revoked_at' => now()])->save();
                        $this->lifecycle->event($record, 'revoked', ['reason' => 'shared_link_revoked', 'issuer_id' => $issuer->id]);
                    }
                });
        }, 3);
    }

    /** Limited context for the authenticated invitation detail; never grants public event access. */
    public function preview(AccountInvitation $invitation, User $viewer): ?Event
    {
        if (! config('features.invitations.event_participation') || ! $invitation->isEventParticipation()) {
            return null;
        }
        $viewer = $viewer->canonical();
        if (! $viewer->isConfirmed() || $viewer->isBlocked() || $viewer->trashed() || $viewer->isAnonymized()) {
            return null;
        }
        $event = Event::query()->find($invitation->scope_id);
        if ($event === null || (! $this->isPlanningContext($event) && ! in_array($event->status, [EventStatusEnum::PUBLISHED, EventStatusEnum::COMPLETED], true))) {
            return null;
        }
        if ($viewer->isSameIdentity((int) $invitation->created_by_user_id)) {
            return $this->canSend($event, $viewer) ? $event : null;
        }
        if (! $viewer->isSameIdentity((int) $invitation->recipient_user_id)) {
            return null;
        }
        if ($invitation->status === 'completed') {
            $participant = $this->participants->effectiveParticipant($event, $viewer);

            return ($participant?->status === EventParticipantStatusEnum::CONFIRMED
                || ($this->gameResult($invitation, $viewer)['admission_active'] ?? false)) ? $event : null;
        }
        if (! $invitation->canManageLink() || $invitation->isExpired()) {
            return null;
        }
        $issuer = User::query()->find($invitation->created_by_user_id)?->canonical();
        $owner = $event->organizerActor()->with('user')->first()?->user?->canonical();
        if ($issuer === null || $owner === null || ! $this->canSend($event, $issuer)
            || $owner->isBlocked() || $owner->trashed() || $owner->isAnonymized()) {
            return null;
        }
        $original = $invitation->events()->where('event', 'created')->first()?->details['organizer_user_id'] ?? null;
        if (! is_int($original) || ! $owner->isSameIdentity($original)) {
            return null;
        }
        try {
            $this->assertPair($issuer, $viewer, $owner);
            if (! $this->externalOrigin($invitation)) {
                $this->assertPrivacy($viewer, $issuer, false);
            }
        } catch (HttpExceptionInterface) {
            return null;
        }

        return $event;
    }

    /** The RSVP price is an estimate/condition of participation, not a payment transaction. */
    public function participationTerms(Event $event): ?array
    {
        if (! $event->is_paid || (int) $event->participant_cost_minor <= 0) {
            return null;
        }
        $terms = [
            'amount_minor' => (int) $event->participant_cost_minor,
            'confirmation_version' => (int) $event->participation_confirmation_version,
            'currency' => 'RUB',
            'comment' => $event->cost_comment,
            'inclusions' => $event->cost_inclusions ?? [],
        ];
        $terms['version'] = hash('sha256', json_encode([
            'event_id' => $event->id,
            'confirmation_version' => $event->participation_confirmation_version,
            ...$terms,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

        return $terms;
    }

    public function findByToken(string $token): AccountInvitation
    {
        $this->assertEnabled();
        abort_unless((bool) preg_match('/^[a-f0-9]{64}$/D', $token), 404);

        return AccountInvitation::query()->eventParticipation()->where('token_hash', hash('sha256', $token))->firstOrFail();
    }

    /** A link can be bound only by a confirmed explicit response, never by GET or registration. */
    public function respondExternal(string $token, User $recipient, string $action, bool $trustAcknowledged = false, ?string $costTermsVersion = null, ?string $declineReason = null): AccountInvitation
    {
        $invitation = $this->findByToken($token);
        abort_unless(in_array($action, ['accept', 'decline', 'interested'], true), 422);
        $issuer = User::query()->find($invitation->created_by_user_id);
        $event = Event::query()->findOrFail($invitation->scope_id);
        $owner = $event->organizerActor()->with('user')->first()?->user;
        abort_unless($issuer !== null && $owner !== null, 403);

        return DB::transaction(function () use ($invitation, $recipient, $issuer, $owner, $event, $action, $trustAcknowledged, $costTermsVersion, $declineReason): AccountInvitation {
            [$issuer, $recipient, $owner] = $this->lockUsers($issuer, $recipient, $owner);
            $event = Event::query()->lockForUpdate()->findOrFail($event->id);
            $record = $this->lockInvitation($invitation, $event);
            abort_unless($record->matchesSourceViewer($recipient), 403);
            if ($record->recipient_user_id !== null) {
                $this->assertRecipient($record, $recipient);

                return $this->respond($record, $recipient, $action, $trustAcknowledged, $costTermsVersion, $declineReason);
            }
            abort_unless($record->recipient_mode === 'single_use_link' && $record->canManageLink() && ! $record->isExpired(), 410);
            $this->assertContext($event);
            $this->assertIssuer($event, $issuer, $owner);
            $original = $record->events()->where('event', 'created')->first()?->details['organizer_user_id'] ?? null;
            abort_unless(is_int($original) && $owner->isSameIdentity($original), 409);
            $this->assertPair($issuer, $recipient, $owner);
            abort_if($this->consents->requiresSetup($recipient), 409);
            abort_if($this->confirmed($event, $recipient), 409);
            abort_if(AccountInvitation::query()->eventParticipation()->where('scope_id', $event->id)
                ->whereIn('recipient_user_id', $recipient->identityIds())->where('status', 'pending')
                ->unexpired()->exists(), 409);
            // The original single-use delivery mode is retained in the created
            // and claim audit. From here onward the record is addressed to
            // this identity and uses the exact same domain path as internal invites.
            $record->forceFill(['recipient_mode' => 'canonical_user', 'recipient_user_id' => $recipient->id])->save();
            $this->lifecycle->event($record, 'recipient_bound', ['recipient_user_id' => $recipient->id, 'source' => 'single_use_link']);

            return $this->respond($record, $recipient, $action, $trustAcknowledged, $costTermsVersion, $declineReason);
        }, 3);
    }

    /** Valid bearer link grants access to the invitation context, not event management or account data. */
    public function externalContext(AccountInvitation $record): ?Event
    {
        if (! $record->isEventParticipation() || ! $record->canManageLink() || $record->isExpired()) {
            return null;
        }
        $event = Event::query()->find($record->scope_id);
        $issuer = User::query()->find($record->created_by_user_id);
        $owner = $event?->organizerActor()->with('user')->first()?->user?->canonical();
        $original = $record->events()->where('event', 'created')->first()?->details['organizer_user_id'] ?? null;
        if ($event === null || $issuer === null || $owner === null || ! is_int($original)
            || ! $owner->isSameIdentity($original) || ! $owner->isConfirmed() || $owner->isBlocked()
            || $owner->isAnonymized() || ! $this->canSend($event, $issuer)) {
            return null;
        }

        return $event;
    }

    /** Read the prologue in an active external invitation without claiming the link. */
    public function externalDiscussionContext(AccountInvitation $record, ?User $viewer): ?Event
    {
        if (! config('features.invitations.event_participation')) {
            return null;
        }
        if (! $record->matchesSourceViewer($viewer)) {
            return null;
        }
        $event = $this->externalContext($record);
        if ($event === null || $viewer === null) {
            return $event;
        }
        $viewer = $viewer->canonical();
        if ($viewer->isBlocked() || $viewer->trashed() || $viewer->isAnonymized()) {
            return null;
        }
        if ($record->recipient_user_id !== null) {
            return $viewer->isSameIdentity((int) $record->recipient_user_id) ? $this->preview($record, $viewer) : null;
        }
        $issuer = User::query()->find($record->created_by_user_id)?->canonical();
        $owner = $event->organizerActor()->with('user')->first()?->user?->canonical();
        if ($issuer === null || $owner === null) {
            return null;
        }
        try {
            $this->assertPair($issuer, $viewer, $owner);
        } catch (HttpExceptionInterface) {
            return null;
        }

        return $event;
    }

    public function accept(AccountInvitation $invitation, User $recipient, bool $trustAcknowledged = false, ?string $costTermsVersion = null): AccountInvitation
    {
        return $this->respond($invitation, $recipient, 'accept', $trustAcknowledged, $costTermsVersion);
    }

    public function decline(AccountInvitation $invitation, User $recipient, ?string $declineReason = null): AccountInvitation
    {
        return $this->respond($invitation, $recipient, 'decline', declineReason: $declineReason);
    }

    public function interested(AccountInvitation $invitation, User $recipient): AccountInvitation
    {
        return $this->respond($invitation, $recipient, 'interested');
    }

    public function revoke(AccountInvitation $invitation, User $issuer): void
    {
        $this->assertEnabled();
        abort_unless($invitation->isEventParticipation(), 404);
        DB::transaction(function () use ($invitation, $issuer): void {
            [$issuer] = $this->lockUsers($issuer);
            $event = Event::query()->lockForUpdate()->findOrFail($invitation->scope_id);
            $record = $this->lockInvitation($invitation, $event);
            $actor = $this->actors->resolve($issuer, null);
            abort_unless(($actor !== null && $this->access->allows($event, $actor,
                EventResponsibilityPermissionEnum::MANAGE_PARTICIPANTS))
                || ($issuer->isSameIdentity((int) $record->created_by_user_id) && $this->canSend($event, $issuer)), 403);
            if ($record->status === 'revoked') {
                return;
            }
            abort_unless($record->canRevokeLink(), 409);
            $record->forceFill(['status' => 'revoked', 'revoked_at' => now()])->save();
            $this->lifecycle->event($record, 'revoked', ['issuer_id' => $issuer->id]);
        }, 3);
    }

    private function respond(AccountInvitation $invitation, User $recipient, string $action, bool $trustAcknowledged = false, ?string $costTermsVersion = null, ?string $declineReason = null): AccountInvitation
    {
        $this->assertEnabled();
        abort_unless($invitation->isEventParticipation(), 404);
        abort_unless($recipient->canonical()->isSameIdentity((int) $invitation->recipient_user_id), 403);

        return DB::transaction(function () use ($invitation, $recipient, $action, $trustAcknowledged, $costTermsVersion, $declineReason): AccountInvitation {
            // Terminal receipts do not require a still-active organizer and
            // never repeat the RSVP/trust mutation.
            if ($action === 'decline' || in_array($invitation->status, ['completed', 'declined'], true)) {
                [$recipient] = $this->lockUsers($recipient);
                $event = Event::query()->lockForUpdate()->findOrFail($invitation->scope_id);
                $record = $this->lockInvitation($invitation, $event);
                $this->assertRecipient($record, $recipient);
                if (($action === 'accept' && $record->status === 'completed')
                    || ($action === 'decline' && $record->status === 'declined')) {
                    return $record;
                }
                abort_unless(! $event->isClosed() && $event->status !== EventStatusEnum::CANCELLED && $action === 'decline' && $record->canManageLink() && ! $record->isExpired(), 410);
                $record->forceFill(['status' => 'declined', 'declined_at' => now(),
                    'declined_by_user_id' => $recipient->id])->save();
                $reason = trim((string) $declineReason);
                if (mb_strlen($reason) > 300) {
                    throw ValidationException::withMessages(['decline_reason' => 'Причина отказа не должна превышать 300 символов.']);
                }
                $this->lifecycle->event($record, 'declined', ['recipient_user_id' => $recipient->id]
                    + ($reason !== '' ? ['reason' => $reason] : []));

                return $record;
            }
            $issuer = User::query()->find($invitation->created_by_user_id);
            $event = Event::query()->findOrFail($invitation->scope_id);
            $owner = $event->organizerActor()->with('user')->first()?->user;
            abort_unless($issuer !== null && $owner !== null, 403);
            [$issuer, $recipient, $owner] = $this->lockUsers($issuer, $recipient, $owner);
            $event = Event::query()->lockForUpdate()->findOrFail($event->id);
            $record = $this->lockInvitation($invitation, $event);
            $this->assertRecipient($record, $recipient);

            if ($action === 'accept' && $record->status === 'completed') {
                return $record;
            }
            abort_unless($record->canManageLink() && ! $record->isExpired(), 410);

            $this->assertContext($event);
            $this->assertIssuer($event, $issuer, $owner);
            $original = $record->events()->where('event', 'created')->first()?->details['organizer_user_id'] ?? null;
            abort_unless(is_int($original) && $owner->isSameIdentity($original), 409);
            $this->assertPair($issuer, $recipient, $owner);
            if (! $this->externalOrigin($record)) {
                $this->assertPrivacy($recipient, $issuer, false);
            }
            abort_if($this->consents->requiresSetup($recipient), 409);
            if ($action === 'interested') {
                abort_if($event->hasEnded(), 409, 'Мероприятие уже состоялось. Подтвердите участие или отклоните приглашение.');
                $this->lifecycle->markInterested($record);

                return $record->refresh();
            }
            $terms = $this->participationTerms($event);
            if (($terms !== null && ($costTermsVersion === null || ! hash_equals($terms['version'], $costTermsVersion)))
                || ($terms === null && $costTermsVersion !== null)) {
                throw ValidationException::withMessages(['cost_terms_version' => 'Условия стоимости изменились или не подтверждены. Проверьте стоимость и подтвердите согласие.']);
            }
            abort_if($this->consents->requiresSetup($recipient), 409);
            $recordTrust = (bool) config('features.invitations.event_trust_recording');
            abort_if($recordTrust && ! $trustAcknowledged, 422);
            // An independent public RSVP is not an invitation-derived result.
            abort_if($this->confirmed($event, $recipient), 409);
            $standalone = $this->standaloneGame($event);
            $created = $record->events()->where('event', 'created')->first()?->details ?? [];
            abort_unless(($created['standalone_game_id'] ?? null) === $standalone?->id, 409,
                'Формат мероприятия изменился. Необходимо новое приглашение.');
            if ($event->hasEnded()) {
                $issuerActor = $this->actors->resolve($issuer, null);
                abort_unless($issuerActor !== null, 403);
                $participant = app(EventAttendanceRecorder::class)->record($event, $record, $issuer, $issuerActor, $recipient);
                $record->forceFill(['accepted_user_id' => $recipient->id, 'accepted_at' => now()])->save();
                $this->lifecycle->event($record, 'accepted', [
                    'recipient_user_id' => $recipient->id, 'event_participant_id' => $participant->id,
                    'participation_terms' => $terms, 'confirmation_version' => (int) $event->participation_confirmation_version,
                    'actual_attendance' => true,
                ]);
                $result = $this->lifecycle->complete($record);
                if ($recordTrust) {
                    $outcome = $this->trust->recordValidatedEventAcceptance($owner, $recipient, (int) $record->id);
                    $this->lifecycle->event($result, 'trust_recording_result', ['result' => $outcome->value]);
                }
                DB::afterCommit(static fn () => event(new EventChanged($event->id)));

                return $result;
            }
            if ($standalone !== null) {
                $issuerActor = $this->actors->resolve($issuer, null);
                $recipientActor = $this->actors->resolve($recipient, null);
                abort_unless($issuerActor !== null && $recipientActor !== null, 403);
                try {
                    $admission = $this->gameAdmissions->acceptPersonalInvitation($standalone, $issuerActor, $recipientActor, $record);
                } catch (InvalidArgumentException $exception) {
                    throw ValidationException::withMessages(['participation' => $exception->getMessage()]);
                }
                $record->forceFill(['accepted_user_id' => $recipient->id, 'accepted_at' => now()])->save();
                $this->lifecycle->event($record, 'accepted', ['recipient_user_id' => $recipient->id,
                    'game_id' => $standalone->id, 'game_admission_id' => $admission->id,
                    'participation_terms' => $terms, 'trust_acknowledged' => $recordTrust && $trustAcknowledged]);
                $this->lifecycle->event($record, 'game_admission_accepted', ['game_id' => $standalone->id,
                    'game_admission_id' => $admission->id]);
                $result = $this->lifecycle->complete($record);
                DB::afterCommit(static fn () => event(new EventChanged($event->id)));

                return $result;
            }
            $previous = $this->participants->effectiveParticipant($event, $recipient);
            abort_if($previous !== null && ($previous->responsibility_contract_membership_id !== null
                || $previous->responsibility_status !== null || ! $previous->hasPlayerRole()), 409);
            try {
                $this->join->handleValidatedInvitation($event, $recipient, $record);
            } catch (InvalidArgumentException $exception) {
                throw ValidationException::withMessages(['participation' => $exception->getMessage()]);
            }
            $participant = $this->participants->effectiveParticipant($event, $recipient);
            abort_unless($participant !== null && $this->confirmed($event, $recipient) && $participant->hasPlayerRole(), 409);
            $record->forceFill(['accepted_user_id' => $recipient->id, 'accepted_at' => now()])->save();
            $this->lifecycle->event($record, 'accepted', ['recipient_user_id' => $recipient->id,
                'event_participant_id' => $participant->id, 'participation_terms' => $terms,
                'confirmation_version' => (int) $event->participation_confirmation_version,
                'preliminary' => $this->isPlanningContext($event) || $event->starts_at === null || $event->venue_id === null]);
            $result = $this->lifecycle->complete($record);
            if ($recordTrust) {
                $outcome = $this->trust->recordValidatedEventAcceptance($owner, $recipient, (int) $record->id);
                $this->lifecycle->event($result, 'trust_recording_result', ['result' => $outcome->value]);
            }

            return $result;
        }, 3);
    }

    private function assertEnabled(): void
    {
        abort_unless(config('features.invitations.event_participation'), 404);
    }

    private function lockInvitation(AccountInvitation $invitation, Event $event): AccountInvitation
    {
        $record = AccountInvitation::query()->eventParticipation()->where('scope_id', $event->id)
            ->lockForUpdate()->findOrFail($invitation->id);
        abort_unless(hash_equals($record->token_hash, $invitation->token_hash), 410);

        return $record;
    }

    private function assertRecipient(AccountInvitation $record, User $recipient): void
    {
        abort_unless($recipient->isSameIdentity((int) $record->recipient_user_id), 403);
        if ($record->accepted_user_id !== null) {
            abort_unless($recipient->isSameIdentity((int) $record->accepted_user_id), 403);
        }
        if ($record->declined_by_user_id !== null) {
            abort_unless($recipient->isSameIdentity((int) $record->declined_by_user_id), 403);
        }
    }

    private function assertContext(Event $event): void
    {
        // Private access is granted only by the validated addressed invitation.
        // Legacy standalone games use the native admission pool instead of an RSVP.
        abort_unless($this->eligible($event), 409);
    }

    private function eligible(Event $event): bool
    {
        return ! $event->isClosed()
            && ((in_array($event->status, [EventStatusEnum::PUBLISHED, EventStatusEnum::COMPLETED], true) && $event->starts_at !== null && $event->ends_at !== null) || $this->isPlanningContext($event))
            && $this->supportsParticipationContext($event)
            && ((! $event->is_paid && (int) $event->participant_cost_minor === 0)
                || ($event->is_paid && ((int) $event->participant_cost_minor > 0 || $this->isPlanningContext($event))))
            && ($event->hasEnded() || $this->standaloneGame($event) === null || $event->starts_at?->isFuture());
    }

    /** Preparation drafts are shareable by invitation, never implicitly published. */
    public function isPlanningContext(Event $event): bool
    {
        return $event->status === EventStatusEnum::DRAFT
            && $event->booking_deferred
            && ($event->isPreparationDraft() || ($event->proposed_time_options !== null && $event->starts_at === null))
            && mb_strlen(trim((string) $event->title)) >= 2
            && $this->standaloneGame($event) === null;
    }

    /** Notify once per current revision, even if several EventChanged events are dispatched. */
    public function notifyReconfirmation(int $eventId): void
    {
        if (! config('features.invitations.event_participation')) {
            return;
        }
        DB::transaction(function () use ($eventId): void {
            $event = Event::query()->lockForUpdate()->find($eventId);
            if ($event === null || $event->status !== EventStatusEnum::PUBLISHED || $event->starts_at === null
                || $event->venue_id === null || $event->hasEnded() || $this->standaloneGame($event) !== null) {
                return;
            }
            // Most EventChanged events do not invalidate participation.
            if (! $event->participants()->where('status', EventParticipantStatusEnum::CONFIRMED->value)
                ->where('confirmation_version', '!=', $event->participation_confirmation_version)->exists()) {
                return;
            }
            $records = AccountInvitation::query()->eventParticipation()->where('scope_id', $eventId)
                ->where('status', 'completed')->orderBy('id')->lockForUpdate()->get();
            foreach ($records as $record) {
                $recipient = User::query()->find($record->accepted_user_id)?->canonical();
                if ($recipient === null || ! $recipient->isConfirmed() || $recipient->isBlocked() || $recipient->isAnonymized()
                    || $this->reconfirmation($record, $recipient) === null) {
                    continue;
                }
                $version = (int) $event->participation_confirmation_version;
                if ($record->events()->where('event', 'reconfirmation_requested')->get()
                    ->contains(fn ($entry) => (int) ($entry->details['confirmation_version'] ?? 0) === $version)) {
                    continue;
                }
                $notification = app(\App\Modules\Notification\Application\UseCases\CreateUserNotificationHandler::class)
                    ->handle(new \App\Modules\Notification\Application\DTO\CreateUserNotificationDTO(
                        userId: (int) $recipient->id,
                        type: \App\Modules\Notification\Domain\Enums\UserNotificationTypeEnum::SYSTEM,
                        title: 'Уточнены условия мероприятия',
                        body: 'Организатор уточнил место или время. Проверьте новые условия и подтвердите участие.',
                        actionUrl: route('account.invitations.show', $record->public_id, absolute: false),
                        actionText: 'Подтвердить участие',
                        payload: ['source' => 'event.participation.reconfirmation', 'event_id' => $eventId,
                            'invitation_id' => $record->id, 'confirmation_version' => $version, 'delivery_channels' => ['in_app']],
                    ), true);
                $this->lifecycle->event($record, 'reconfirmation_requested', ['confirmation_version' => $version, 'notification_id' => $notification->id]);
            }
        }, 3);
    }

    /** Receipt remains immutable; later confirmation is an independent participation decision. */
    public function reconfirmation(AccountInvitation $record, User $viewer): ?array
    {
        if (! $record->isEventParticipation() || $record->status !== 'completed'
            || ! $viewer->isSameIdentity((int) $record->accepted_user_id)) {
            return null;
        }
        $event = Event::query()->find($record->scope_id);
        if ($event === null || $event->status !== EventStatusEnum::PUBLISHED || $event->starts_at === null
            || $event->venue_id === null || $event->hasEnded() || $this->standaloneGame($event) !== null) {
            return null;
        }
        $participant = $this->participants->effectiveParticipant($event, $viewer);
        if ($participant?->status !== EventParticipantStatusEnum::CONFIRMED
            || $participant->confirmation_version === $event->participation_confirmation_version
            || ! $participant->hasPlayerRole()) {
            return null;
        }

        $latest = AccountInvitation::query()->eventParticipation()->where('scope_id', $event->id)
            ->whereIn('accepted_user_id', $viewer->identityIds())->where('status', 'completed')->latest('id')->value('id');
        if ((int) $latest !== (int) $record->id) {
            return null;
        }

        return ['version' => (int) $event->participation_confirmation_version,
            'cost_terms' => $this->participationTerms($event)];
    }

    public function pendingReconfirmationInvitation(Event $event, User $user): ?AccountInvitation
    {
        if (! config('features.invitations.event_participation')) {
            return null;
        }
        $record = AccountInvitation::query()->eventParticipation()->where('scope_id', $event->id)
            ->whereIn('accepted_user_id', $user->identityIds())->where('status', 'completed')->latest('id')->first();

        return $record !== null && $this->reconfirmation($record, $user) !== null ? $record : null;
    }

    public function reconfirm(AccountInvitation $invitation, User $recipient, int $version, ?string $costTermsVersion, bool $attending = true): AccountInvitation
    {
        $this->assertEnabled();
        abort_unless($invitation->isEventParticipation() && $invitation->status === 'completed', 409);
        return DB::transaction(function () use ($invitation, $recipient, $version, $costTermsVersion, $attending): AccountInvitation {
            [$recipient] = $this->lockUsers($recipient);
            $event = Event::query()->lockForUpdate()->findOrFail($invitation->scope_id);
            $record = $this->lockInvitation($invitation, $event);
            $this->assertRecipient($record, $recipient);
            abort_unless($record->status === 'completed' && $recipient->isSameIdentity((int) $record->accepted_user_id), 403);
            $context = $this->reconfirmation($record, $recipient);
            abort_unless($context !== null && $context['version'] === $version, 409);
            abort_if($this->consents->requiresSetup($recipient), 409);
            if (! $attending) {
                try {
                    app(\App\Modules\Event\Application\UseCases\SetEventParticipationHandler::class)->handle(
                        $event->routeIdentifier(), $recipient, EventParticipantStatusEnum::LEFT);
                } catch (InvalidArgumentException $exception) {
                    throw ValidationException::withMessages(['participation' => $exception->getMessage()]);
                }
                $this->lifecycle->event($record, 'participation_reconfirmation_declined', [
                    'recipient_user_id' => $recipient->id, 'confirmation_version' => $version,
                ]);

                return $record->refresh();
            }
            $terms = $context['cost_terms'];
            if (($terms !== null && ($costTermsVersion === null || ! hash_equals($terms['version'], $costTermsVersion)))
                || ($terms === null && $costTermsVersion !== null)) {
                throw ValidationException::withMessages(['cost_terms_version' => 'Условия стоимости изменились. Подтвердите актуальную стоимость.']);
            }
            try {
                $this->join->handleValidatedInvitation($event, $recipient, $record, true);
            } catch (InvalidArgumentException $exception) {
                throw ValidationException::withMessages(['participation' => $exception->getMessage()]);
            }
            $this->lifecycle->event($record, 'participation_reconfirmed', [
                'recipient_user_id' => $recipient->id, 'confirmation_version' => $version, 'participation_terms' => $terms,
            ]);

            return $record->refresh();
        }, 3);
    }

    /**
     * A primary game in an event-first container is not the event's admission
     * boundary. Only the legacy standalone sporting flow owns the whole pool.
     */
    public function standaloneGame(Event $event): ?Game
    {
        if ($event->type !== EventTypeEnum::GAME || $event->primary_game_id === null) {
            return null;
        }
        $game = $event->primaryGame()->first();

        return $game !== null && ! $game->uses_event_planning && $game->hasSportConfiguration() ? $game : null;
    }

    private function supportsParticipationContext(Event $event): bool
    {
        if ($event->hasEnded()) {
            return app(\App\Modules\Event\Application\UseCases\SetEventClosureHandler::class)->supports($event);
        }

        $game = $this->standaloneGame($event);
        if ($game === null) {
            return true;
        }

        return $game->recruitment_mode === GameRecruitmentModeEnum::INDIVIDUAL_DRAFT
            && $game->status === GameStatusEnum::SCHEDULED && $game->actual_started_at === null
            && $game->sides_confirmed_at === null
            && ! $game->tournamentMatch()->exists();
    }

    /** Read current sporting outcome; acceptance alone is not roster confirmation. */
    public function gameResult(AccountInvitation $record, User $viewer): ?array
    {
        if (! $record->isEventParticipation() || $record->status !== 'completed'
            || (! $viewer->isSameIdentity((int) $record->accepted_user_id)
                && ! $viewer->isSameIdentity((int) $record->created_by_user_id))) {
            return null;
        }
        $accepted = $record->events()->where('event', 'accepted')->first()?->details ?? [];
        if (! is_int($accepted['game_admission_id'] ?? null) || ! is_int($accepted['game_id'] ?? null)) {
            return null;
        }
        $event = Event::query()->find($record->scope_id);
        $game = $event?->games()->find($accepted['game_id']);
        $recipient = User::query()->find($record->accepted_user_id)?->canonical();
        $admission = $game?->admissions()->find($accepted['game_admission_id']);
        $active = $event !== null && $game !== null && $recipient !== null
            && $recipient->isSameIdentity((int) $admission?->user_id)
            && $admission?->status === GameAdmissionStatusEnum::ACCEPTED
            && $event->status !== EventStatusEnum::CANCELLED && $game->status !== GameStatusEnum::CANCELLED;
        $confirmed = $active && $this->confirmed($event, $recipient) && $game->rosterEntries()
            ->whereIn('user_id', $recipient->identityIds())->where('status', '!=', GameRosterStatusEnum::EXCLUDED->value)->exists();

        return ['admission_active' => $active, 'participation_confirmed' => $confirmed];
    }

    /**
     * Called on the event's native sporting transition after formation.
     * Acceptance of an admission is not enough: require the actual roster
     * and confirmed event participant, original consent and current identity/ACL.
     */
    public function finalizeGameTrust(int $eventId): void
    {
        if (! config('features.invitations.event_participation') || ! config('features.invitations.event_trust_recording')) {
            return;
        }
        $event = Event::query()->find($eventId);
        $game = $event === null ? null : $this->standaloneGame($event);
        if ($game === null || $game->sides_confirmed_at === null || $event->status !== EventStatusEnum::PUBLISHED) {
            return;
        }
        AccountInvitation::query()->eventParticipation()->where('scope_id', $eventId)->where('status', 'completed')
            ->whereHas('events', fn ($query) => $query->where('event', 'game_admission_accepted'))
            ->whereDoesntHave('events', fn ($query) => $query->where('event', 'trust_recording_result'))
            ->chunkById(50, function ($records) use ($eventId): void {
                foreach ($records as $record) {
                    $this->finalizeOneGameTrust($eventId, $record);
                }
            });
    }

    private function finalizeOneGameTrust(int $eventId, AccountInvitation $record): void
    {
        $accepted = $record->events()->where('event', 'accepted')->first()?->details ?? [];
        if (($accepted['trust_acknowledged'] ?? false) !== true) {
            return;
        }
        $created = $record->events()->where('event', 'created')->first()?->details ?? [];
        $owner = User::query()->find($created['organizer_user_id'] ?? 0);
        $recipient = User::query()->find($record->accepted_user_id);
        $issuer = User::query()->find($record->created_by_user_id);
        if ($owner === null || $recipient === null || $issuer === null) {
            return;
        }
        try {
            DB::transaction(function () use ($eventId, $record, $owner, $recipient, $issuer): void {
                [$owner, $recipient, $issuer] = $this->lockUsers($owner, $recipient, $issuer);
                $event = Event::query()->lockForUpdate()->findOrFail($eventId);
                $record = $this->lockInvitation($record, $event);
                if ($record->status !== 'completed' || $record->events()->where('event', 'trust_recording_result')->exists()
                    || $event->status !== EventStatusEnum::PUBLISHED) {
                    return;
                }
                $this->assertRecipient($record, $recipient);
                $this->assertIssuer($event, $issuer, $owner);
                $this->assertPair($issuer, $recipient, $owner);
                $this->assertPrivacy($recipient, $issuer, false);
                $game = $this->standaloneGame($event);
                if ($game === null || $game->sides_confirmed_at === null
                    || ! ($this->gameResult($record, $recipient)['participation_confirmed'] ?? false)) {
                    return;
                }
                $outcome = $this->trust->recordValidatedEventAcceptance($owner, $recipient, (int) $record->id);
                $this->lifecycle->event($record, 'trust_recording_result', ['result' => $outcome->value]);
            }, 3);
        } catch (HttpExceptionInterface) {
            // Current ACL, identity, or privacy no longer permits the grant.
        }
    }

    private function assertIssuer(Event $event, User $issuer, User $owner): void
    {
        $actor = $this->actors->resolve($issuer, null);
        abort_unless(($actor !== null && $this->access->allows($event, $actor,
            EventResponsibilityPermissionEnum::MANAGE_PARTICIPANTS))
            || $this->participantMayInvite($event, $issuer), 403);
        abort_unless($event->organizerActor()->whereIn('user_id', $owner->identityIds())->exists(), 409);
    }

    private function externalOrigin(AccountInvitation $record): bool
    {
        return ($record->events()->where('event', 'created')->first()?->details['recipient_mode'] ?? null) === 'single_use_link';
    }

    private function assertPrivacy(User $recipient, User $issuer, bool $search): void
    {
        abort_unless($this->privacy->allows($recipient, $issuer, UserPrivacySettingTypeEnum::GROUP_INVITATIONS)
            && (! $search || $this->privacy->allows($recipient, $issuer, UserPrivacySettingTypeEnum::DISCOVERABILITY)), 403);
    }

    private function confirmed(Event $event, User $user): bool
    {
        $participant = $this->participants->effectiveParticipant($event, $user);

        return $participant?->status === EventParticipantStatusEnum::CONFIRMED
            && $participant->confirmation_version === $event->participation_confirmation_version;
    }

    private function assertPair(User $issuer, User $recipient, User $owner): void
    {
        abort_if($issuer->id === $recipient->id || $owner->id === $recipient->id, 403);
        foreach ([$issuer, $owner] as $sender) {
            $pair = $this->trust->inspect($sender, $recipient);
            abort_unless($pair !== null && ! $pair->hasBlock, 403);
        }
    }

    /** User locks precede the event lock, matching the ordinary RSVP limiter. */
    private function lockUsers(User ...$users): array
    {
        $roots = array_map(fn (User $user) => $user->canonical(), $users);
        $sets = array_map(fn (User $user) => $this->identityRows($user), $roots);
        $ids = array_values(array_unique(array_merge(...$sets)));
        User::withTrashed()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get(['id']);

        return array_map(function (User $root, array $ids): User {
            $fresh = User::query()->find($root->id);
            abort_unless($fresh !== null && $fresh->canonical_user_id === null && $this->identityRows($fresh) === $ids
                && $fresh->isConfirmed() && ! $fresh->isBlocked() && ! $fresh->isAnonymized(), 403);

            return $fresh;
        }, $roots, $sets);
    }

    private function identityRows(User $user): array
    {
        return User::withTrashed()->where(fn ($query) => $query->whereKey($user->id)->orWhere('canonical_user_id', $user->id))
            ->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all();
    }
}
