<?php

namespace App\Modules\Identity\Application\Services;

use App\Modules\Identity\Domain\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use LogicException;

/** Shared canonical identity lock order for personal blocks, trust and direct send. */
final class UserIdentityPairLock
{
    /** Historical physical aliases carry removal/block evidence, not identity proof. */
    public function ids(User $root): array
    {
        return User::withTrashed()
            ->where(fn (Builder $q) => $q->whereKey($root->id)->orWhere('canonical_user_id', $root->id))
            ->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all();
    }

    /**
     * Re-resolve fresh identities, lock all known physical rows in the same
     * order as canonical merge, then check the snapshot again. Historical
     * (including soft-deleted) aliases can carry blocks/removal evidence.
     * Never treat an unresolved/cyclic/deleted identity as a new root.
     *
     * @return array{User, User, list<int>, list<int>}|null
     */
    public function lock(User $owner, User $trusted): ?array
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Identity pair lock requires a transaction.');
        }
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
            || $ownerInput->isAnonymized() || $trustedInput->isAnonymized()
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

    public function liveRoot(int $id): ?User
    {
        $user = User::query()->find($id);
        if ($user === null || $user->isAnonymized()) {
            return null;
        }
        $root = $user->canonical();

        return $root !== null && $root->canonical_user_id === null && ! $root->trashed() && ! $root->isAnonymized() ? $root : null;
    }
}
