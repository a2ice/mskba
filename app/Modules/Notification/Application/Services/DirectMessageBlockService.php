<?php

namespace App\Modules\Notification\Application\Services;

use App\Modules\Identity\Application\Services\UserTrustConnectionLifecycle;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Notification\Domain\Models\DirectConversation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/** One personal blacklist for messaging and staged personal trust. */
final class DirectMessageBlockService
{
    public function blockedBy(User $viewer, User $other): bool
    {
        return DB::table('direct_message_blocks')
            ->whereIn('blocker_user_id', $this->identityRows($viewer->canonical()))
            ->whereIn('blocked_user_id', $this->identityRows($other->canonical()))->exists();
    }

    public function blockedBetween(User $first, User $second): bool
    {
        $one = $this->identityRows($first->canonical());
        $two = $this->identityRows($second->canonical());

        return DB::table('direct_message_blocks')->where(function ($q) use ($one, $two): void {
            $q->where(fn ($sub) => $sub->whereIn('blocker_user_id', $one)->whereIn('blocked_user_id', $two))
                ->orWhere(fn ($sub) => $sub->whereIn('blocker_user_id', $two)->whereIn('blocked_user_id', $one));
        })->exists();
    }

    /** Persist exactly one timeline event for each actual state transition. */
    public function update(User $viewer, User $other, bool $blocked): bool
    {
        $viewer = $viewer->canonical();
        $other = $other->canonical();
        abort_if($viewer->id === $other->id || $viewer->isBlocked() || $viewer->trashed()
            || $viewer->isAnonymized() || $other->trashed() || $other->isAnonymized(), 403);

        return DB::transaction(function () use ($viewer, $other, $blocked): bool {
            $ids = [(int) $viewer->id, (int) $other->id];
            sort($ids);
            $viewerIds = $this->identityRows($viewer);
            $otherIds = $this->identityRows($other);
            $all = array_values(array_unique([...$viewerIds, ...$otherIds]));
            // Root and historical alias rows follow the trust/merge lock order.
            User::withTrashed()->whereIn('id', $all)->orderBy('id')->lockForUpdate()->get(['id']);
            $viewer = User::query()->findOrFail($viewer->id);
            $other = User::query()->findOrFail($other->id);
            abort_unless($viewer->canonical_user_id === null && $other->canonical_user_id === null
                && $this->identityRows($viewer) === $viewerIds && $this->identityRows($other) === $otherIds
                && ! $viewer->isBlocked() && ! $viewer->isAnonymized() && ! $other->isAnonymized(), 409);

            $query = DB::table('direct_message_blocks')->whereIn('blocker_user_id', $viewerIds)
                ->whereIn('blocked_user_id', $otherIds);
            $wasBlocked = (clone $query)->exists();
            if ($blocked && ! $wasBlocked) {
                DB::table('direct_message_blocks')->insertOrIgnore([
                    'blocker_user_id' => $viewer->id, 'blocked_user_id' => $other->id,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            // Record against an actual blacklist entry, BEFORE unblocking.
            // A historical block is equally valid; unblocking cannot revive a
            // previously recorded trust edge. No empty trust edges are made.
            if ($blocked || $wasBlocked) {
                app(UserTrustConnectionLifecycle::class)->recordExistingPersonalBlock($viewer, $other);
            }
            if (! $blocked && $wasBlocked) {
                $query->delete();
            }
            if ($blocked === $wasBlocked) {
                return false;
            }
            $conversation = DirectConversation::query()->where('user_low_id', $ids[0])
                ->where('user_high_id', $ids[1])->first();
            // Blocking before the first message must not create an empty conversation.
            if ($conversation !== null) {
                $conversation->messages()->create([
                    'sender_user_id' => $viewer->id,
                    'kind' => $blocked ? 'blocked' : 'unblocked',
                    'body' => $blocked ? 'Пользователь заблокирован' : 'Блокировка снята',
                ]);
                $conversation->touch();
            }

            return true;
        }, 3);
    }

    /** Include historical aliases so old physical block rows remain effective. */
    private function identityRows(User $root): array
    {
        return User::withTrashed()->where(fn (Builder $q) => $q
            ->whereKey($root->id)->orWhere('canonical_user_id', $root->id))
            ->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all();
    }
}
