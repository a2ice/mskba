<?php

namespace App\Modules\Identity\Application\Services;

use App\Modules\Identity\Application\DTO\UserTrustPairSnapshot;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Identity\Domain\Models\UserTrustConnection;
use App\Modules\Identity\Domain\Models\UserTrustConnectionEvent;
use App\Modules\Identity\Domain\Enums\UserTrustGrantResult;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Internal lifecycle foundation. Not a privacy/permission check, route or
 * invitation acceptance handler. A caller must establish the acting identity.
 * Internal recording only; no active access policy, reactivation or blacklist mutation.
 */
final class UserTrustConnectionLifecycle
{
    public function inspect(User $owner, User $trusted): ?UserTrustPairSnapshot
    {
        return DB::transaction(function () use ($owner, $trusted): ?UserTrustPairSnapshot {
            $pair = $this->lockPair($owner, $trusted);
            if ($pair === null) {
                return null;
            }

            [$ownerRoot, $trustedRoot, $ownerIds, $trustedIds] = $pair;
            $edges = $this->edges($ownerIds, $trustedIds);

            $blocked = $this->blocked($ownerRoot, $trustedRoot, $ownerIds, $trustedIds);

            return new UserTrustPairSnapshot(
                ownerId: (int) $ownerRoot->id,
                trustedId: (int) $trustedRoot->id,
                hasRecordedConnection: (clone $edges)->whereNull('removed_at')->exists(),
                hasRemoval: (clone $edges)->whereNotNull('removed_at')->exists(),
                hasBlock: $blocked,
            );
        });
    }

    /**
     * Remove only the acting owner's direction, including old physical alias
     * pairs. Keep all provenance and existing tombstones. A retry is a no-op.
     * This internal method does not grant, restore or expose access.
     */
    public function remove(User $owner, User $trusted): bool
    {
        return DB::transaction(function () use ($owner, $trusted): bool {
            $pair = $this->lockPair($owner, $trusted);
            if ($pair === null || $pair[0]->isBlocked()) {
                throw new InvalidArgumentException('Доверенная связь недоступна для изменения.');
            }

            [$ownerRoot, , $ownerIds, $trustedIds] = $pair;
            $edges = $this->edges($ownerIds, $trustedIds)
                ->whereNull('removed_at')->orderBy('id')->lockForUpdate()->get();
            if ($edges->isEmpty()) {
                return false;
            }

            $now = now();
            $key = 'manual-removal:'.Str::uuid();
            foreach ($edges as $edge) {
                $edge->update(['removed_at' => $now]);
                $edge->events()->create([
                    'actor_user_id' => $ownerRoot->id,
                    'action' => 'removed',
                    'event_key' => $key,
                    'reason' => 'Manual removal by connection owner',
                    'occurred_at' => $now,
                ]);
            }

            return true;
        });
    }


    /**
     * Inactive storage primitive for a future, explicitly accepted personal
     * event invitation. The domain caller MUST already hold the invitation
     * lock in an outer transaction and validate its immutable source, actor,
     * recipient, organizer, actual acceptance and all current domain gates.
     * An integer alone is NOT proof. Never call for a public/ordinary join.
     *
     * Both directions receive provenance together or neither does. Existing
     * historical removal in either direction suppresses this whole grant;
     * a later invitation must not silently restore even one removed edge.
     * Existing independent reverse edges are not revoked by suppression.
     */
    public function recordValidatedEventAcceptance(User $organizer, User $acceptingUser, int $invitationId): UserTrustGrantResult
    {
        return $this->recordValidatedAcceptance($organizer, $acceptingUser, $invitationId, 'event_invitation');
    }

    /** Only the explicit personal invitation adapter may call this boundary. */
    public function recordValidatedPersonalAcceptance(User $issuer, User $recipient, int $invitationId): UserTrustGrantResult
    {
        return $this->recordValidatedAcceptance($issuer, $recipient, $invitationId, 'personal_invitation');
    }

    private function recordValidatedAcceptance(User $organizer, User $acceptingUser, int $invitationId, string $sourceType): UserTrustGrantResult
    {
        if ($invitationId <= 0 || DB::transactionLevel() === 0) {
            throw new InvalidArgumentException('Validated invitation transaction required.');
        }

        return DB::transaction(function () use ($organizer, $acceptingUser, $invitationId, $sourceType): UserTrustGrantResult {
            $pair = $this->lockPair($organizer, $acceptingUser);
            if ($pair === null) {
                return UserTrustGrantResult::Unavailable;
            }

            [$owner, $trusted, $ownerIds, $trustedIds] = $pair;
            if ($this->blocked($owner, $trusted, $ownerIds, $trustedIds)) {
                return UserTrustGrantResult::Suppressed;
            }

            $outgoing = $this->edges($ownerIds, $trustedIds)->orderBy('id')->lockForUpdate()->get();
            $incoming = $this->edges($trustedIds, $ownerIds)->orderBy('id')->lockForUpdate()->get();
            if ($outgoing->contains(fn (UserTrustConnection $edge): bool => $edge->removed_at !== null)
                || $incoming->contains(fn (UserTrustConnection $edge): bool => $edge->removed_at !== null)) {
                return UserTrustGrantResult::Suppressed;
            }

            // The caller's source lock serializes even attempts involving
            // different user pairs. Check global source provenance, including
            // aliases; never repair or reassign a partial/conflicting ledger.
            $prior = UserTrustConnectionEvent::query()
                ->where('source_type', $sourceType)
                ->where('source_id', $invitationId)
                ->where('action', 'granted')
                ->orderBy('id')->get(['connection_id']);
            if ($prior->isNotEmpty()) {
                $first = $prior->filter(fn (UserTrustConnectionEvent $event): bool => $outgoing->contains('id', $event->connection_id))->count();
                $second = $prior->filter(fn (UserTrustConnectionEvent $event): bool => $incoming->contains('id', $event->connection_id))->count();

                return $prior->count() === 2 && $first === 1 && $second === 1
                    ? UserTrustGrantResult::AlreadyRecorded
                    : UserTrustGrantResult::ConflictingSource;
            }

            $now = now();
            foreach ([[$owner, $trusted, $outgoing], [$trusted, $owner, $incoming]] as [$from, $to, $existing]) {
                // Prefer a canonical pair, otherwise retain its oldest live
                // physical edge. Do not fork duplicate edges across aliases.
                $edge = $existing->first(fn (UserTrustConnection $connection): bool => $connection->owner_user_id === $from->id && $connection->trusted_user_id === $to->id)
                    ?? $existing->first()
                    ?? UserTrustConnection::query()->create([
                        'owner_user_id' => $from->id,
                        'trusted_user_id' => $to->id,
                    ]);
                $edge->events()->create([
                    'actor_user_id' => $trusted->id,
                    'action' => 'granted',
                    'event_key' => str_replace('_', '-', $sourceType).':'.$invitationId,
                    'source_type' => $sourceType,
                    'source_id' => $invitationId,
                    'reason' => 'Validated '.str_replace('_', ' ', $sourceType).' acceptance',
                    'occurred_at' => $now,
                ]);
            }

            return UserTrustGrantResult::Recorded;
        });
    }

    /**
     * Inactive storage boundary for a confirmed personal blacklist action.
     * The future caller must establish the actor, use the same outer
     * transaction and acquire the canonical identity locks in the same order
     * before changing the blacklist. This method does not modify that list.
     *
     * A block suppresses both existing directions permanently until a
     * separately agreed explicit renewal. Removing the block never restores
     * either edge. No empty edges or history are created for unknown pairs.
     *
     * @return int Number of physical edges newly tombstoned.
     */
    public function recordExistingPersonalBlock(User $blocker, User $blocked): int
    {
        if (DB::transactionLevel() === 0) {
            throw new InvalidArgumentException('Existing block transaction required.');
        }

        return DB::transaction(function () use ($blocker, $blocked): int {
            $pair = $this->lockPair($blocker, $blocked);
            if ($pair === null || $pair[0]->isBlocked()) {
                throw new InvalidArgumentException('Доверенная связь недоступна для изменения.');
            }

            [$blockerRoot, , $blockerIds, $blockedIds] = $pair;
            if (! DB::table('direct_message_blocks')
                ->whereIn('blocker_user_id', $blockerIds)
                ->whereIn('blocked_user_id', $blockedIds)->exists()) {
                throw new InvalidArgumentException('Personal block not found for acting identity.');
            }

            $edges = UserTrustConnection::query()
                ->where(function (Builder $query) use ($blockerIds, $blockedIds): void {
                    $query->where(fn (Builder $q) => $q->whereIn('owner_user_id', $blockerIds)
                        ->whereIn('trusted_user_id', $blockedIds))
                        ->orWhere(fn (Builder $q) => $q->whereIn('owner_user_id', $blockedIds)
                            ->whereIn('trusted_user_id', $blockerIds));
                })->whereNull('removed_at')->orderBy('id')->lockForUpdate()->get();

            if ($edges->isEmpty()) {
                return 0;
            }

            $now = now();
            $key = 'personal-block:'.Str::uuid();
            foreach ($edges as $edge) {
                $edge->update(['removed_at' => $now]);
                $edge->events()->create([
                    'actor_user_id' => $blockerRoot->id,
                    'action' => 'removed',
                    'event_key' => $key,
                    'reason' => 'Personal blacklist suppression',
                    'occurred_at' => $now,
                ]);
            }

            return $edges->count();
        });
    }

    /** @param list<int> $ownerIds @param list<int> $trustedIds */
    private function blocked(User $ownerRoot, User $trustedRoot, array $ownerIds, array $trustedIds): bool
    {
        return $ownerRoot->isBlocked() || $trustedRoot->isBlocked()
                || DB::table('direct_message_blocks')
                    ->where(function ($query) use ($ownerIds, $trustedIds): void {
                        $query->where(fn ($q) => $q->whereIn('blocker_user_id', $ownerIds)
                            ->whereIn('blocked_user_id', $trustedIds))
                            ->orWhere(fn ($q) => $q->whereIn('blocker_user_id', $trustedIds)
                                ->whereIn('blocked_user_id', $ownerIds));
                    })->exists();
    }

    /** @param list<int> $ownerIds @param list<int> $trustedIds
     * @return Builder<UserTrustConnection>
     */
    private function edges(array $ownerIds, array $trustedIds): Builder
    {
        return UserTrustConnection::query()
            ->whereIn('owner_user_id', $ownerIds)->whereIn('trusted_user_id', $trustedIds);
    }

    /**
     * Re-resolve fresh identities, lock all known physical rows in the same
     * order as canonical merge, then check the snapshot again. Historical
     * (including soft-deleted) aliases can carry blocks/removal evidence.
     * Never treat an unresolved/cyclic/deleted identity as a new root.
     *
     * @return array{User, User, list<int>, list<int>}|null
     */
    private function lockPair(User $owner, User $trusted): ?array
    {
        $first = $this->liveRoot((int) $owner->id);
        $second = $this->liveRoot((int) $trusted->id);
        if ($first === null || $second === null || $first->id === $second->id) {
            return null;
        }

        $rootIds = [(int) $first->id, (int) $second->id];
        $rows = User::withTrashed()
            ->where(fn (Builder $q) => $q->whereIn('id', $rootIds)->orWhereIn('canonical_user_id', $rootIds))
            ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $ownerRoot = $rows->get($rootIds[0]);
        $trustedRoot = $rows->get($rootIds[1]);
        if ($ownerRoot === null || $trustedRoot === null
            || $ownerRoot->trashed() || $trustedRoot->trashed()
            || $ownerRoot->isAnonymized() || $trustedRoot->isAnonymized()
            || $ownerRoot->canonical_user_id !== null || $trustedRoot->canonical_user_id !== null) {
            return null;
        }

        $ownerIds = $rows->filter(fn (User $u): bool => $u->id === $ownerRoot->id
            || $u->canonical_user_id === $ownerRoot->id)->keys()->map(fn ($id): int => (int) $id)->values()->all();
        $trustedIds = $rows->filter(fn (User $u): bool => $u->id === $trustedRoot->id
            || $u->canonical_user_id === $trustedRoot->id)->keys()->map(fn ($id): int => (int) $id)->values()->all();
        $ownerInput = $rows->get($owner->id);
        $trustedInput = $rows->get($trusted->id);
        if ($ownerInput === null || $trustedInput === null
            || $ownerInput->trashed() || $trustedInput->trashed()
            || ! in_array((int) $owner->id, $ownerIds, true)
            || ! in_array((int) $trusted->id, $trustedIds, true)) {
            return null;
        }

        // If a concurrent merge changed the membership of the locked roots,
        // refuse this snapshot; do not silently acquire a new set of locks.
        $currentIds = User::withTrashed()
            ->where(fn (Builder $q) => $q->whereIn('id', $rootIds)->orWhereIn('canonical_user_id', $rootIds))
            ->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all();
        if ($currentIds !== $rows->keys()->map(fn ($id): int => (int) $id)->all()) {
            return null;
        }

        return [$ownerRoot, $trustedRoot, $ownerIds, $trustedIds];
    }

    private function liveRoot(int $id): ?User
    {
        $user = User::query()->find($id);
        $root = $user?->canonical();

        return $root !== null && $root->canonical_user_id === null && ! $root->trashed() && ! $root->isAnonymized() ? $root : null;
    }
}
