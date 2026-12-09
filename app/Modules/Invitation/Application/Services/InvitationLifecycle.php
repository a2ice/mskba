<?php

namespace App\Modules\Invitation\Application\Services;

use App\Modules\Invitation\Domain\Models\AccountInvitation;
use App\Modules\Event\Domain\Enums\EventParticipantStatusEnum;
use App\Modules\Event\Domain\Models\EventParticipant;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Invitation\Domain\Enums\InvitationRecipientModeEnum;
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

    /**
     * Record the one successful recipient of an individual attendance invitation.
     * The domain adapter must hold the event and identity locks, check the
     * issuer, consent and eligibility, and persist the actual participation in
     * THIS transaction before calling this method. No participation is granted here.
     */
    public function completeAttendance(AccountInvitation $invitation, User $recipient, EventParticipant $participant): AccountInvitation
    {
        $this->assertTransaction();
        $record = AccountInvitation::query()->lockForUpdate()->findOrFail($invitation->id);
        abort_unless($record->isEventAttendance() && hash_equals($record->token_hash, $invitation->token_hash), 410);
        $recipient = $recipient->canonical();
        abort_unless($recipient->isConfirmed() && ! $recipient->trashed() && ! $recipient->isBlocked()
            && ! $recipient->isAnonymized(), 403);
        if ($record->recipient_mode === InvitationRecipientModeEnum::CANONICAL_USER->value) {
            abort_unless($recipient->isSameIdentity((int) $record->recipient_user_id), 403);
        }
        if ($record->accepted_user_id !== null) {
            abort_unless($recipient->isSameIdentity((int) $record->accepted_user_id), 403);
            abort_unless($record->status === 'completed', 409);
            return $record;
        }
        abort_unless($record->status === 'pending' && ! $record->isExpired(), 410);
        $participant = EventParticipant::query()->findOrFail($participant->id);
        abort_unless((int) $participant->event_id === (int) $record->scope_id
            && $recipient->isSameIdentity((int) $participant->user_id)
            && $participant->status === EventParticipantStatusEnum::CONFIRMED
            && $participant->confirmation_version === $participant->event->participation_confirmation_version, 409);
        $record->forceFill(['accepted_user_id' => $recipient->id, 'accepted_at' => now()])->save();
        $this->event($record, 'accepted', ['recipient_user_id' => $recipient->id, 'event_participant_id' => $participant->id]);

        return $this->complete($record);
    }

    public function event(AccountInvitation $record, string $event, array $details = []): void
    {
        $record->events()->create(['event' => $event, 'details' => $details, 'created_at' => now()]);
        app(EventInvitationHistoryInvalidator::class)->invitation($record);
    }

    private function assertTransaction(): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Invitation domain transitions require a transaction.');
        }
    }
}
