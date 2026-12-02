<?php

namespace App\Modules\Identity\Application\Services;

use App\Modules\Identity\Application\DTO\UserTrustPairSnapshot;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Identity\Domain\Models\UserTrustConnection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Internal lifecycle foundation. Not a privacy/permission check, route or
 * invitation acceptance handler. A caller must establish the acting identity.
 * No grants, reactivation or modification of the existing blacklist.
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

            $blocked = $ownerRoot->isBlocked() || $trustedRoot->isBlocked()
                || DB::table('direct_message_blocks')
                    ->where(function ($query) use ($ownerIds, $trustedIds): void {
                        $query->where(fn ($q) => $q->whereIn('blocker_user_id', $ownerIds)
                            ->whereIn('blocked_user_id', $trustedIds))
                            ->orWhere(fn ($q) => $q->whereIn('blocker_user_id', $trustedIds)
                                ->whereIn('blocked_user_id', $ownerIds));
                    })->exists();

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

        return $root !== null && $root->canonical_user_id === null && ! $root->trashed() ? $root : null;
    }
}
