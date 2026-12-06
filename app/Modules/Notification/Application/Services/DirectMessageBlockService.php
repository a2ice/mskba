<?php

namespace App\Modules\Notification\Application\Services;

use App\Modules\Identity\Application\Services\UserIdentityPairLock;
use App\Modules\Identity\Application\Services\UserTrustConnectionLifecycle;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Notification\Domain\Models\DirectConversation;
use Illuminate\Support\Facades\DB;

/** Personal direct-message blacklist, independent of account-level moderation. */
final class DirectMessageBlockService
{
    public function blockedBy(User $viewer, User $other): bool
    {
        $pairs = app(UserIdentityPairLock::class);
        $viewer = $pairs->liveRoot((int) $viewer->id);
        $other = $pairs->liveRoot((int) $other->id);
        if ($viewer === null || $other === null || $viewer->id === $other->id) {
            return false;
        }

        return DB::table('direct_message_blocks')
            ->whereIn('blocker_user_id', $pairs->ids($viewer))
            ->whereIn('blocked_user_id', $pairs->ids($other))->exists();
    }

    public function blockedBetween(User $first, User $second): bool
    {
        $pairs = app(UserIdentityPairLock::class);
        $first = $pairs->liveRoot((int) $first->id);
        $second = $pairs->liveRoot((int) $second->id);
        if ($first === null || $second === null || $first->id === $second->id) {
            return true;
        }

        $one = $pairs->ids($first);
        $two = $pairs->ids($second);

        return DB::table('direct_message_blocks')->where(function ($q) use ($one, $two): void {
            $q->where(fn ($sub) => $sub->whereIn('blocker_user_id', $one)->whereIn('blocked_user_id', $two))
                ->orWhere(fn ($sub) => $sub->whereIn('blocker_user_id', $two)->whereIn('blocked_user_id', $one));
        })->exists();
    }

    /** Persist exactly one timeline event for each actual state transition. */
    public function update(User $viewer, User $other, bool $blocked): bool
    {
        return DB::transaction(function () use ($viewer, $other, $blocked): bool {
            $pair = app(UserIdentityPairLock::class)->lock($viewer, $other);
            abort_unless($pair !== null && ! $pair[0]->isBlocked(), 403);
            [$viewer, $other, $viewerIds, $otherIds] = $pair;
            $existing = DB::table('direct_message_blocks')
                ->whereIn('blocker_user_id', $viewerIds)->whereIn('blocked_user_id', $otherIds);
            $hadBlock = (clone $existing)->exists();

            if ($blocked) {
                if (! $hadBlock) {
                    DB::table('direct_message_blocks')->insert([
                        'blocker_user_id' => $viewer->id, 'blocked_user_id' => $other->id,
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
                // Also reconcile an old block on a physical alias. Suppression
                // is atomic with the blacklist and never creates empty edges.
                app(UserTrustConnectionLifecycle::class)->recordExistingPersonalBlock($viewer, $other);
                $changed = ! $hadBlock;
            } else {
                if ($hadBlock) {
                    // Preserve historical block suppression even when the block
                    // predates the trust integration. Unblock must not restore it.
                    app(UserTrustConnectionLifecycle::class)->recordExistingPersonalBlock($viewer, $other);
                    $existing->delete();
                }
                $changed = $hadBlock;
            }

            if (! $changed) {
                return false;
            }
            $ids = [(int) $viewer->id, (int) $other->id];
            sort($ids);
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
}
