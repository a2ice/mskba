<?php

namespace App\Modules\Event\Infrastructure\Listeners;

use App\Modules\Event\Domain\Events\EventChanged;
use App\Modules\Invitation\Application\Services\EventParticipationInvitationService;
use Illuminate\Support\Facades\DB;

final class NotifyEventInvitationReconfirmation
{
    public function handle(EventChanged $event): void
    {
        if (! config('features.invitations.event_participation')) {
            return;
        }
        $notify = static fn () => app(EventParticipationInvitationService::class)->notifyReconfirmation($event->eventId);
        if (DB::transactionLevel() > 0) {
            DB::afterCommit($notify);
        } else {
            $notify();
        }
    }
}
