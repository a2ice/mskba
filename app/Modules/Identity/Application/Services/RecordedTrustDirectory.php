<?php

namespace App\Modules\Identity\Application\Services;

use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as Query;

/**
 * Read projection of recorded personal trust, not a permission rule.
 * Resolve historical physical endpoints to live roots, collapse aliases,
 * and fail closed on a tombstone or a block in the requested direction.
 */
final class RecordedTrustDirectory
{
    /** @return Builder<User> */
    public function peers(User $owner, bool $inverse = false): Builder
    {
        $owner = $owner->canonical();
        $fresh = User::query()->find($owner->id);
        $query = User::query()->whereNull('users.canonical_user_id')
            ->whereNull('users.anonymized_at')->where('users.status', UserStatusEnum::CONFIRMED->value)
            ->whereKeyNot($owner->id);
        if ($fresh === null || ! $fresh->isConfirmed() || $fresh->trashed() || $fresh->isAnonymized()
            || $fresh->canonical_user_id !== null) {
            return $query->whereRaw('1 = 0');
        }

        $ids = User::withTrashed()->where(fn (Builder $q) => $q
            ->whereKey($owner->id)->orWhere('canonical_user_id', $owner->id))
            ->pluck('id')->all();
        $own = $inverse ? 'trusted_user_id' : 'owner_user_id';
        $peer = $inverse ? 'owner_user_id' : 'trusted_user_id';

        // A tombstone on any physical alias edge suppresses that direction,
        // even if another physical row is still marked as recorded.
        $query->whereExists(fn (Query $q) => $this->edge($q, $own, $peer, $ids)->whereNull('edge.removed_at'))
            ->whereNotExists(fn (Query $q) => $this->edge($q, $own, $peer, $ids)->whereNotNull('edge.removed_at'));

        // An existing personal block in either direction overrides all
        // physical aliases, including soft-deleted historical aliases.
        return $this->withoutBlocks($query, $owner);
    }

    /** Apply the same alias-aware block predicate to a canonical User query. */
    public function withoutBlocks(Builder $query, User $viewer): Builder
    {
        $viewer = $viewer->canonical();
        $ids = User::withTrashed()->where(fn (Builder $q) => $q
            ->whereKey($viewer->id)->orWhere('canonical_user_id', $viewer->id))
            ->pluck('id')->all();

        return $query
            ->whereNotExists(fn (Query $q) => $this->block($q, 'blocker_user_id', 'blocked_user_id', $ids))
            ->whereNotExists(fn (Query $q) => $this->block($q, 'blocked_user_id', 'blocker_user_id', $ids));
    }

    private function edge(Query $q, string $own, string $peer, array $ids): Query
    {
        return $q->selectRaw('1')->from('user_trust_connections as edge')
            ->join('users as endpoint', 'endpoint.id', '=', 'edge.'.$peer)
            ->whereIn('edge.'.$own, $ids)
            ->whereRaw('COALESCE(endpoint.canonical_user_id, endpoint.id) = users.id');
    }

    private function block(Query $q, string $own, string $peer, array $ids): Query
    {
        return $q->selectRaw('1')->from('direct_message_blocks as block_row')
            ->join('users as endpoint', 'endpoint.id', '=', 'block_row.'.$peer)
            ->whereIn('block_row.'.$own, $ids)
            ->whereRaw('COALESCE(endpoint.canonical_user_id, endpoint.id) = users.id');
    }
}
