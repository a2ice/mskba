<?php

namespace App\Modules\Invitation\Application\Services;

use App\Modules\Invitation\Domain\Models\AccountInvitation;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Shared technical interaction and lifecycle writes. Domain adapters own
 * authorization and lock ordering for decisions and completion.
 */
final class InvitationLifecycle
{
    public function seen(AccountInvitation $invitation): void
    {
        if ($invitation->status !== 'pending' || $invitation->isExpired()) {
            return;
        }

        DB::transaction(function () use ($invitation): void {
            $record = AccountInvitation::query()->lockForUpdate()->findOrFail($invitation->id);
            if ($record->status !== 'pending' || $record->isExpired()
                || ! hash_equals($record->token_hash, $invitation->token_hash)) {
                return;
            }

            $record->increment('views_count');
            if ($record->viewed_at === null) {
                $fields = ['viewed_at' => now()];
                if (in_array($record->progress, ['created', 'sent'], true)) {
                    $fields['progress'] = 'viewed';
                }
                $record->forceFill($fields)->save();
                $this->event($record, 'viewed');
            }
        });
    }

    public function markInterested(AccountInvitation $invitation): bool
    {
        return DB::transaction(function () use ($invitation): bool {
            $record = AccountInvitation::query()->lockForUpdate()->findOrFail($invitation->id);
            if (! $record->canManageLink() || $record->isExpired()
                || ! hash_equals($record->token_hash, $invitation->token_hash)) {
                return false;
            }

            if ($record->interested_at === null) {
                $fields = ['interested_at' => now()];
                if (in_array($record->progress, ['created', 'sent', 'viewed'], true)) {
                    $fields['progress'] = 'interested';
                }
                $record->forceFill($fields)->save();
                $this->event($record, 'interested');
            }

            return true;
        }, 3);
    }

    /** Caller holds the domain and invitation row locks and checked all ACL. */
    public function progress(AccountInvitation $record, string $stage, array $details = []): void
    {
        $this->assertTransaction();
        if ($record->progress !== $stage) {
            $record->forceFill(['progress' => $stage])->save();
            $this->event($record, $stage, $details);
        }
    }

    /** Completion records the adapter's actual domain result, not a grant. */
    public function complete(AccountInvitation $record): AccountInvitation
    {
        $this->assertTransaction();
        if ($record->status === 'completed') {
            return $record->refresh();
        }
        if ($record->status !== 'pending' || $record->accepted_user_id === null) {
            throw new LogicException('Only an accepted pending invitation can complete.');
        }
        $record->forceFill(['status' => 'completed', 'progress' => 'completed', 'completed_at' => now()])->save();
        $this->event($record, 'completed');

        return $record->refresh();
    }

    public function event(AccountInvitation $record, string $event, array $details = []): void
    {
        $record->events()->create(['event' => $event, 'details' => $details, 'created_at' => now()]);
    }

    private function assertTransaction(): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Invitation domain transitions require a transaction.');
        }
    }
}
