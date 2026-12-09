<?php

namespace App\Modules\Invitation\Application\Services;

use App\Modules\Event\Application\Services\EventIdentityParticipationService;
use App\Modules\Event\Application\Services\EventManagementAccess;
use App\Modules\Event\Domain\Enums\EventParticipantRoleEnum;
use App\Modules\Event\Domain\Enums\EventParticipantStatusEnum;
use App\Modules\Event\Domain\Enums\EventResponsibilityPermissionEnum;
use App\Modules\Event\Domain\Enums\EventStatusEnum;
use App\Modules\Event\Domain\Events\EventChanged;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Identity\Application\Services\CurrentActorResolver;
use App\Modules\Identity\Application\Services\PersonalDataDistributionConsentService;
use App\Modules\Identity\Application\Services\UserPrivacyAccessService;
use App\Modules\Identity\Application\Services\UserTrustConnectionLifecycle;
use App\Modules\Identity\Domain\Enums\UserTrustGrantResult;
use App\Modules\Identity\Domain\Enums\UserPrivacySettingTypeEnum;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Invitation\Domain\Models\AccountInvitation;
use App\Modules\Tournament\Domain\Models\TournamentMatch;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Individual historical attendance, never a public RSVP or a sporting roster
 * correction. Call accept only after an explicit authenticated decision.
 */
final class EventAttendanceInvitationService
{
    public function __construct(
        private readonly InvitationLifecycle $lifecycle,
        private readonly EventManagementAccess $access,
        private readonly CurrentActorResolver $actors,
        private readonly EventIdentityParticipationService $participants,
        private readonly UserPrivacyAccessService $privacy,
        private readonly PersonalDataDistributionConsentService $consents,
    ) {}

    /** Read-only authorization for the organizer page and its entry points. */
    public function canManage(Event $event, ?User $user): bool
    {
        $user = $user?->canonical();
        if ($user === null || ! $user->isConfirmed() || $user->isBlocked()
            || $user->trashed() || $user->isAnonymized()) {
            return false;
        }

        return $user->system_role === \App\Modules\Identity\Domain\Enums\UserSystemRoleEnum::SUPERADMIN
            || app(\App\Modules\Contract\Application\Services\EntityContractManager::class)
                ->allows($user, \App\Modules\Contract\Domain\Enums\ContractMembershipScopeTypeEnum::EVENT,
                    $event->id, EventResponsibilityPermissionEnum::MANAGE_PARTICIPANTS->value);
    }

    public function canIssue(Event $event, ?User $user): bool
    {
        return $this->canManage($event, $user) && $this->eligibleContext($event);
    }

    /** Rotate a still-pending invitation without creating another participant slot. */
    public function rotate(AccountInvitation $invitation, User $issuer): string
    {
        abort_unless($invitation->isEventAttendance(), 404);
        $token = bin2hex(random_bytes(32));
        DB::transaction(function () use ($invitation, $issuer, $token): void {
            $event = Event::query()->lockForUpdate()->findOrFail($invitation->scope_id);
            $record = $this->lockInvitation($invitation, $event);
            $this->assertAttendanceContext($event);
            [$issuer] = $this->lockIdentities($issuer);
            $this->assertIssuer($event, $issuer);
            abort_unless($issuer->isSameIdentity((int) $record->created_by_user_id), 403);
            abort_unless($record->canManageLink() && ! $record->isExpired(), 410);
            $record->forceFill(['token_hash' => hash('sha256', $token)])->save();
            $this->lifecycle->event($record, 'link_rotated', ['issuer_id' => $issuer->id]);
        }, 3);

        return $token;
    }

    /** @return array{0: AccountInvitation, 1: string} The raw token is returned only to the issuer. */
    public function issue(Event $event, User $issuer, ?User $recipient = null, int $days = 7): array
    {
        if ($days < 1 || $days > 30) {
            throw ValidationException::withMessages(['days' => 'Срок ссылки должен быть от 1 до 30 дней.']);
        }
        $token = bin2hex(random_bytes(32));

        $record = DB::transaction(function () use ($event, $issuer, $recipient, $days, $token): AccountInvitation {
            $event = Event::query()->lockForUpdate()->findOrFail($event->id);
            $this->assertAttendanceContext($event);
            [$issuer, $recipient] = $this->lockIdentities($issuer, $recipient);
            $this->assertIssuer($event, $issuer);
            if ($recipient !== null) {
                $this->assertPair($issuer, $recipient);
                abort_unless($this->privacy->allows($recipient, $issuer, UserPrivacySettingTypeEnum::DISCOVERABILITY)
                    && $this->privacy->allows($recipient, $issuer, UserPrivacySettingTypeEnum::GROUP_INVITATIONS), 403);
                $existing = $this->participants->effectiveParticipant($event, $recipient);
                abort_if($existing?->status === EventParticipantStatusEnum::CONFIRMED
                    && $existing->confirmation_version === $event->participation_confirmation_version
                    && $existing->hasPlayerRole(), 409);
                abort_if(AccountInvitation::query()->where('category', 'user')->where('purpose', 'event_attendance')
                    ->where('scope_type', 'event')->where('scope_id', $event->id)
                    ->whereIn('recipient_user_id', $recipient->identityIds())
                    ->where('status', 'pending')->where('expires_at', '>', now())->exists(), 409);
            }
            $record = AccountInvitation::query()->create([
                'public_id' => (string) Str::uuid(),
                'token_hash' => hash('sha256', $token),
                'category' => 'user', 'purpose' => 'event_attendance',
                'scope_type' => 'event', 'scope_id' => $event->id,
                'recipient_mode' => $recipient === null ? 'single_use_link' : 'canonical_user',
                'recipient_user_id' => $recipient?->id,
                'contact_type' => null, 'contact_value' => null, 'role' => null,
                'title' => 'Подтверждение фактического участия',
                'status' => 'pending', 'progress' => 'created',
                'created_by_user_id' => $issuer->id, 'expires_at' => now()->addDays($days),
            ]);
            $this->lifecycle->event($record, 'created', [
                'issuer_id' => $issuer->id,
                'organizer_user_id' => $this->organizer($event)?->id,
            ]);

            return $record;
        }, 3);

        return [$record, $token];
    }

    public function findByToken(string $token): AccountInvitation
    {
        abort_unless((bool) preg_match('/^[a-f0-9]{64}$/D', $token), 404);
        $record = AccountInvitation::query()->where('token_hash', hash('sha256', $token))->firstOrFail();
        abort_unless($record->isEventAttendance(), 404);

        return $record;
    }

    public function revoke(AccountInvitation $invitation, User $actor): void
    {
        abort_unless($invitation->isEventAttendance(), 404);
        DB::transaction(function () use ($invitation, $actor): void {
            $event = Event::query()->lockForUpdate()->findOrFail($invitation->scope_id);
            $record = $this->lockInvitation($invitation, $event);
            [$actor] = $this->lockIdentities($actor);
            $this->assertIssuer($event, $actor);
            if ($record->status === 'revoked') {
                return;
            }
            abort_unless($record->canRevokeLink(), 409);
            $record->forceFill(['status' => 'revoked', 'revoked_at' => now()])->save();
            $this->lifecycle->event($record, 'revoked', ['issuer_id' => $actor->id]);
        }, 3);
    }

    public function accept(AccountInvitation $invitation, User $recipient, bool $trustAcknowledged = false): AccountInvitation
    {
        abort_unless($invitation->isEventAttendance(), 404);

        return DB::transaction(function () use ($invitation, $recipient, $trustAcknowledged): AccountInvitation {
            $event = Event::query()->lockForUpdate()->findOrFail($invitation->scope_id);
            $record = $this->lockInvitation($invitation, $event);
            // A completed link is a read-only receipt for its own recipient,
            // not a grant that can be replayed after a later correction.
            if ($record->status === 'completed') {
                [$recipient] = $this->lockIdentities($recipient);
                abort_unless($record->accepted_user_id !== null
                    && $recipient->isSameIdentity((int) $record->accepted_user_id), 403);

                return $record;
            }
            abort_unless($record->canManageLink() && ! $record->isExpired(), 410);
            $this->assertAttendanceContext($event);
            $issuer = User::query()->find($record->created_by_user_id);
            abort_unless($issuer !== null, 403);
            $recordTrust = (bool) config('features.invitations.event_trust_recording');
            abort_if($recordTrust && ! $trustAcknowledged, 422);
            $organizer = $recordTrust ? $this->organizer($event) : null;
            [$issuer, $recipient, $organizer] = $this->lockIdentities($issuer, $recipient, $organizer);
            $issuerActor = $this->assertIssuer($event, $issuer);
            $this->assertPair($issuer, $recipient);
            abort_if($this->consents->requiresSetup($recipient), 409);
            if ($record->recipient_user_id !== null) {
                abort_unless($recipient->isSameIdentity((int) $record->recipient_user_id)
                    && $this->privacy->allows($recipient, $issuer, UserPrivacySettingTypeEnum::GROUP_INVITATIONS), 403);
            }

            $participant = $this->participants->effectiveParticipant($event, $recipient);
            abort_if($participant?->role === EventParticipantRoleEnum::ORGANIZER, 409);
            abort_if($participant?->status === EventParticipantStatusEnum::CONFIRMED
                && $participant->confirmation_version === $event->participation_confirmation_version
                && $participant->hasPlayerRole(), 409);
            // Do not reactivate an unrelated delegated responsibility.
            abort_if($participant !== null && ($participant->responsibility_contract_membership_id !== null
                || $participant->responsibility_status !== null), 409);
            $previous = $participant?->status?->value;
            $attributes = [
                'role' => EventParticipantRoleEnum::PARTICIPANT,
                'participation_roles' => array_values(array_unique([...($participant?->participation_roles ?? []), 'player'])),
                'status' => EventParticipantStatusEnum::CONFIRMED,
                // Actual recording time, never a fabricated historical RSVP.
                'joined_at' => $participant?->joined_at ?? now(),
                'left_at' => null,
                'confirmation_version' => $event->participation_confirmation_version,
                'status_changed_by_actor_id' => $issuerActor->id,
                'status_changed_at' => now(),
            ];
            if ($participant === null) {
                $participant = $event->participants()->create(['user_id' => $recipient->id, ...$attributes]);
            } else {
                $participant->update($attributes);
            }
            $this->lifecycle->event($record, 'attendance_recorded', [
                'event_participant_id' => $participant->id,
                'issuer_id' => $issuer->id, 'recipient_user_id' => $recipient->id,
                'previous_status' => $previous,
            ]);
            $result = $this->lifecycle->completeAttendance($record, $recipient, $participant);
            if ($recordTrust) {
                $this->recordTrust($result, $recipient, $organizer);
            }
            // No admission, wallet, payment, rewards, booking or game-roster writes.
            DB::afterCommit(static fn () => event(new EventChanged($event->id)));

            return $result;
        }, 3);
    }


    /**
     * The organizer is the event owner, not necessarily the issuing delegate.
     * Snapshot at issuance and verify again under the event lock on acceptance.
     * No trust may be transferred to a different owner by an old invitation.
     */
    private function organizer(Event $event): ?User
    {
        $organizer = $event->organizerActor()->with('user')->first()?->user?->canonical();

        return $organizer !== null && $organizer->isConfirmed() && ! $organizer->isBlocked()
            && ! $organizer->trashed() && ! $organizer->isAnonymized() ? $organizer : null;
    }

    private function recordTrust(AccountInvitation $record, User $recipient, ?User $organizer): void
    {
        // This is a staged writer only. Privacy/recipient access is unchanged.
        $result = UserTrustGrantResult::Unavailable;
        $source = $record->events()->where('event', 'created')->first()?->details ?? [];
        $original = $source['organizer_user_id'] ?? null;
        if ($organizer !== null && is_int($original) && $organizer->isSameIdentity($original)) {
            $result = app(UserTrustConnectionLifecycle::class)
                ->recordValidatedEventAcceptance($organizer, $recipient, (int) $record->id);
        }
        // Never fabricate a successful connection when its independent
        // suppression or historical provenance prevents a grant.
        $this->lifecycle->event($record, 'trust_recording_result', ['result' => $result->value]);
    }

    private function lockInvitation(AccountInvitation $invitation, Event $event): AccountInvitation
    {
        $record = AccountInvitation::query()->lockForUpdate()->findOrFail($invitation->id);
        abort_unless($record->isEventAttendance() && (int) $record->scope_id === (int) $event->id
            && hash_equals($record->token_hash, $invitation->token_hash), 410);

        return $record;
    }

    private function assertAttendanceContext(Event $event): void
    {
        abort_unless($this->eligibleContext($event), 409);
    }

    private function eligibleContext(Event $event): bool
    {
        if ($event->isClosed()) {
            return false;
        }

        if ($event->status !== EventStatusEnum::COMPLETED
            && ! ($event->status === EventStatusEnum::PUBLISHED && $event->starts_at !== null
                && $event->starts_at->lessThanOrEqualTo(now()))) {
            return false;
        }

        // Official match amendments require their own sport authority and workflow.
        // A tournament match may be any internal game, not only the primary.
        // Historical soft-deleted match provenance is also authoritative.
        return ! TournamentMatch::withTrashed()->where(function ($query) use ($event): void {
            $query->whereIn('game_id', $event->games()->select('games.id'));
            if ($event->primary_game_id !== null) {
                $query->orWhere('game_id', $event->primary_game_id);
            }
        })->exists();
    }

    private function assertIssuer(Event $event, User $issuer): \App\Modules\Identity\Domain\Models\Actor
    {
        $actor = $this->actors->resolve($issuer, null);
        abort_unless($actor !== null && $this->access->allows($event, $actor,
            EventResponsibilityPermissionEnum::MANAGE_PARTICIPANTS), 403);

        return $actor;
    }

    /** Event -> invitation (if present) -> all identity rows sorted by ID. */
    private function lockIdentities(User $first, ?User $second = null, ?User $third = null): array
    {
        $roots = [$first->canonical(), $second?->canonical(), $third?->canonical()];
        $sets = array_map(fn (?User $user) => $user === null ? [] : $this->historicalIds($user), $roots);
        $ids = array_values(array_unique([...$sets[0], ...$sets[1], ...$sets[2]]));
        User::withTrashed()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get(['id']);
        $fresh = [];
        foreach ($roots as $index => $root) {
            if ($root === null) {
                $fresh[] = null;
                continue;
            }
            $user = User::query()->find($root->id);
            abort_unless($user !== null && $user->canonical_user_id === null
                && $this->historicalIds($user) === $sets[$index] && $user->isConfirmed()
                && ! $user->isBlocked() && ! $user->isAnonymized() && ! $user->trashed(), 403);
            $fresh[] = $user;
        }

        return $fresh;
    }

    /** Include soft-deleted physical aliases carrying historical blocks/removals. */
    private function historicalIds(User $user): array
    {
        return User::withTrashed()
            ->where(fn ($query) => $query->whereKey($user->id)->orWhere('canonical_user_id', $user->id))
            ->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all();
    }

    private function assertPair(User $issuer, User $recipient): void
    {
        abort_if($issuer->id === $recipient->id, 403);
        // Read the existing directed blacklist across aliases as well as roots.
        $one = $this->historicalIds($issuer);
        $two = $this->historicalIds($recipient);
        abort_if(DB::table('direct_message_blocks')->where(function ($query) use ($one, $two): void {
            $query->where(fn ($pair) => $pair->whereIn('blocker_user_id', $one)->whereIn('blocked_user_id', $two))
                ->orWhere(fn ($pair) => $pair->whereIn('blocker_user_id', $two)->whereIn('blocked_user_id', $one));
        })->exists(), 403);
    }
}
