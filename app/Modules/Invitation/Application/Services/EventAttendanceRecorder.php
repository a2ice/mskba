<?php

namespace App\Modules\Invitation\Application\Services;

use App\Modules\Event\Application\Services\EventIdentityParticipationService;
use App\Modules\Event\Domain\Enums\EventParticipantRoleEnum;
use App\Modules\Event\Domain\Enums\EventParticipantStatusEnum;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Event\Domain\Models\EventParticipant;
use App\Modules\Identity\Domain\Models\Actor;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Invitation\Domain\Models\AccountInvitation;
use Illuminate\Support\Facades\DB;
use LogicException;

/** Shared writer for validated factual participation. No sporting or financial mutations. */
final class EventAttendanceRecorder
{
    public function __construct(
        private readonly EventIdentityParticipationService $participants,
        private readonly InvitationLifecycle $lifecycle,
    ) {}

    /** Caller holds the event and identity locks and has validated the invitation and ACL. */
    public function record(Event $event, AccountInvitation $record, User $issuer, Actor $issuerActor, User $recipient): EventParticipant
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Attendance recording requires the invitation transaction.');
        }

        abort_unless(! $event->isClosed() && ($record->isEventAttendance() || $record->isEventParticipation())
            && (int) $record->scope_id === (int) $event->id && $record->canManageLink() && ! $record->isExpired(), 410);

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

        return $participant;
    }
}
