<?php

namespace App\Modules\Invitation\Application\Services;

use App\Modules\Event\Application\Services\EventIdentityParticipationService;
use App\Modules\Event\Application\Services\EventManagementAccess;
use App\Modules\Event\Application\UseCases\JoinEventHandler;
use App\Modules\Event\Domain\Enums\EventParticipantStatusEnum;
use App\Modules\Event\Domain\Enums\EventResponsibilityPermissionEnum;
use App\Modules\Event\Domain\Enums\EventStatusEnum;
use App\Modules\Event\Domain\Enums\EventTypeEnum;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Identity\Application\Services\CurrentActorResolver;
use App\Modules\Identity\Application\Services\PersonalDataDistributionConsentService;
use App\Modules\Identity\Application\Services\UserPrivacyAccessService;
use App\Modules\Identity\Application\Services\UserTrustConnectionLifecycle;
use App\Modules\Identity\Domain\Enums\UserPrivacySettingTypeEnum;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Invitation\Domain\Models\AccountInvitation;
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

    /** @return array{AccountInvitation,string} */
    public function issue(Event $event, User $issuer, User $recipient, int $days = 7): array
    {
        $this->assertEnabled();
        if ($days < 1 || $days > 30) {
            throw ValidationException::withMessages(['days' => 'Срок приглашения от 1 до 30 дней.']);
        }
        $token = bin2hex(random_bytes(32));

        $record = DB::transaction(function () use ($event, $issuer, $recipient, $days, $token): AccountInvitation {
            $owner = $event->organizerActor()->with('user')->first()?->user;
            abort_unless($owner !== null, 409);
            [$issuer, $recipient, $owner] = $this->lockUsers($issuer, $recipient, $owner);
            $event = Event::query()->lockForUpdate()->findOrFail($event->id);
            $this->assertContext($event);
            $this->assertIssuer($event, $issuer, $owner);
            $this->assertPair($issuer, $recipient, $owner);
            $this->assertPrivacy($recipient, $issuer, true);
            abort_if($this->confirmed($event, $recipient), 409);
            abort_if(AccountInvitation::query()->eventParticipation()
                ->where('scope_id', $event->id)->whereIn('recipient_user_id', $recipient->identityIds())
                ->where('status', 'pending')->where('expires_at', '>', now())->exists(), 409);
            $expires = now()->addDays($days)->min($event->starts_at);
            $record = AccountInvitation::query()->create([
                'public_id' => (string) Str::uuid(), 'token_hash' => hash('sha256', $token),
                'category' => 'user', 'purpose' => 'event_participation', 'scope_type' => 'event',
                'scope_id' => $event->id, 'recipient_mode' => 'canonical_user', 'recipient_user_id' => $recipient->id,
                'contact_type' => null, 'contact_value' => null, 'role' => null,
                'title' => 'Приглашение на мероприятие', 'status' => 'pending', 'progress' => 'created',
                'created_by_user_id' => $issuer->id, 'expires_at' => $expires,
            ]);
            $this->lifecycle->event($record, 'created', ['issuer_id' => $issuer->id, 'organizer_user_id' => $owner->id]);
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

        return [$record, $token];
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
        if ($event === null || $event->status !== EventStatusEnum::PUBLISHED) {
            return null;
        }
        if ($viewer->isSameIdentity((int) $invitation->created_by_user_id)) {
            return $this->canIssue($event, $viewer) ? $event : null;
        }
        if (! $viewer->isSameIdentity((int) $invitation->recipient_user_id)) {
            return null;
        }
        if ($invitation->status === 'completed') {
            return $this->confirmed($event, $viewer) ? $event : null;
        }
        if (! $invitation->canManageLink() || $invitation->isExpired()) {
            return null;
        }
        $issuer = User::query()->find($invitation->created_by_user_id)?->canonical();
        $owner = $event->organizerActor()->with('user')->first()?->user?->canonical();
        if ($issuer === null || $owner === null || ! $this->canIssue($event, $issuer)
            || $owner->isBlocked() || $owner->trashed() || $owner->isAnonymized()) {
            return null;
        }
        $original = $invitation->events()->where('event', 'created')->first()?->details['organizer_user_id'] ?? null;
        if (! is_int($original) || ! $owner->isSameIdentity($original)) {
            return null;
        }
        try {
            $this->assertPair($issuer, $viewer, $owner);
            $this->assertPrivacy($viewer, $issuer, false);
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

    public function accept(AccountInvitation $invitation, User $recipient, bool $trustAcknowledged = false, ?string $costTermsVersion = null): AccountInvitation
    {
        return $this->respond($invitation, $recipient, 'accept', $trustAcknowledged, $costTermsVersion);
    }

    public function decline(AccountInvitation $invitation, User $recipient): AccountInvitation
    {
        return $this->respond($invitation, $recipient, 'decline');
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
            abort_unless($actor !== null && $this->access->allows($event, $actor,
                EventResponsibilityPermissionEnum::MANAGE_PARTICIPANTS), 403);
            if ($record->status === 'revoked') {
                return;
            }
            abort_unless($record->canRevokeLink(), 409);
            $record->forceFill(['status' => 'revoked', 'revoked_at' => now()])->save();
            $this->lifecycle->event($record, 'revoked', ['issuer_id' => $issuer->id]);
        }, 3);
    }

    private function respond(AccountInvitation $invitation, User $recipient, string $action, bool $trustAcknowledged = false, ?string $costTermsVersion = null): AccountInvitation
    {
        $this->assertEnabled();
        abort_unless($invitation->isEventParticipation(), 404);
        abort_unless($recipient->canonical()->isSameIdentity((int) $invitation->recipient_user_id), 403);

        return DB::transaction(function () use ($invitation, $recipient, $action, $trustAcknowledged, $costTermsVersion): AccountInvitation {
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
                abort_unless($action === 'decline' && $record->canManageLink() && ! $record->isExpired(), 410);
                $record->forceFill(['status' => 'declined', 'declined_at' => now(),
                    'declined_by_user_id' => $recipient->id])->save();
                $this->lifecycle->event($record, 'declined', ['recipient_user_id' => $recipient->id]);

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
            $this->assertPrivacy($recipient, $issuer, false);
            if ($action === 'interested') {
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
                'event_participant_id' => $participant->id, 'participation_terms' => $terms]);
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
        // Standalone sports admissions still require their own adapter.
        abort_unless($this->eligible($event), 409);
    }

    private function eligible(Event $event): bool
    {
        return $event->status === EventStatusEnum::PUBLISHED
            && $event->type !== EventTypeEnum::GAME && $event->primary_game_id === null
            && ((! $event->is_paid && (int) $event->participant_cost_minor === 0)
                || ($event->is_paid && (int) $event->participant_cost_minor > 0))
            && $event->starts_at !== null && $event->starts_at->isFuture()
            && $event->ends_at !== null && $event->ends_at->isFuture();
    }

    private function assertIssuer(Event $event, User $issuer, User $owner): void
    {
        $actor = $this->actors->resolve($issuer, null);
        abort_unless($actor !== null && $this->access->allows($event, $actor,
            EventResponsibilityPermissionEnum::MANAGE_PARTICIPANTS), 403);
        abort_unless($event->organizerActor()->whereIn('user_id', $owner->identityIds())->exists(), 409);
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
