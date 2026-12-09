<?php

namespace App\Modules\Identity\Application\Services;

use App\Modules\Identity\Domain\Models\User;
use App\Modules\Identity\Domain\Models\UserTrustConnection;
use App\Modules\Invitation\Application\Services\InvitationLifecycle;
use App\Modules\Invitation\Domain\Models\AccountInvitation;
use App\Modules\Invitation\Domain\Models\EventInvitationLink;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/**
 * Called only by authorized account deletion/restoration handlers inside
 * their transaction, after locking and validating the affected identities.
 * A trust relationship is not an account restoration entitlement.
 */
final class UserSocialDeletionBoundary
{
    /** @param list<int> $rootIds */
    public function suppressLocked(array $rootIds, User $actor): void
    {
        if (DB::transactionLevel() === 0 || $rootIds === []) {
            throw new LogicException('Locked account lifecycle transaction required.');
        }

        // Include historical aliases; the caller holds the root locks.
        // Every trust writer must lock those roots before mutating edges.
        $ids = User::withTrashed()->where(fn (Builder $q) => $q
            ->whereIn('id', $rootIds)->orWhereIn('canonical_user_id', $rootIds))
            ->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $now = now();
        $key = 'account-lifecycle:'.Str::uuid();

        $edges = UserTrustConnection::query()->whereNull('removed_at')
            ->where(fn (Builder $q) => $q->whereIn('owner_user_id', $ids)->orWhereIn('trusted_user_id', $ids))
            ->orderBy('id')->lockForUpdate()->get();
        foreach ($edges as $edge) {
            $edge->update(['removed_at' => $now]);
            $edge->events()->create([
                'actor_user_id' => $actor->id,
                'action' => 'removed',
                'event_key' => $key,
                'reason' => 'Account deletion or restoration suppression',
                'occurred_at' => $now,
            ]);
        }

        // Pending personal/domain invitations are not transferable consent
        // for a restored account. Completed and administrative history stays
        // intact; no membership, booking, contract or wallet is modified.
        $sources = EventInvitationLink::query()->whereNull('revoked_at')
            ->where(fn (Builder $q) => $q->whereIn('created_by_user_id', $ids)->orWhereIn('organizer_user_id', $ids))
            ->orderBy('id')->lockForUpdate()->get();
        foreach ($sources as $source) {
            $source->forceFill(['revoked_at' => $now])->save();
            app(\App\Modules\Invitation\Application\Services\EventInvitationHistoryInvalidator::class)->changed((int) $source->event_id, (int) $source->created_by_user_id);
        }
        $records = AccountInvitation::query()->where('category', 'user')
            ->whereIn('purpose', ['personal_connection', 'event_participation', 'event_attendance', 'group_membership'])
            ->where('status', 'pending')->whereNull('accepted_user_id')
            ->where(fn (Builder $q) => $q->whereIn('created_by_user_id', $ids)->orWhereIn('recipient_user_id', $ids)
                ->orWhereIn('source_viewer_user_id', $ids)->orWhereIn('event_invitation_link_id', $sources->modelKeys()))
            ->orderBy('id')->lockForUpdate()->get();
        $lifecycle = app(InvitationLifecycle::class);
        foreach ($records as $record) {
            $record->forceFill(['status' => 'revoked', 'revoked_at' => $now])->save();
            $lifecycle->event($record, 'revoked', [
                'actor_user_id' => $actor->id, 'reason' => 'account_lifecycle',
            ]);
        }
    }
}
