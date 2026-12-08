<?php

namespace App\Modules\Event\Infrastructure\Listeners;

use App\Modules\Event\Domain\Events\EventChanged;
use App\Modules\Invitation\Application\Services\EventParticipationInvitationService;
use Illuminate\Support\Facades\DB;

final class FinalizeGameInvitationTrust
{
    public function handle(EventChanged $event): void
    {
        if (! config('features.invitations.event_participation') || ! config('features.invitations.event_trust_recording')) {
            return;
        }
        $finalize = static fn () => app(EventParticipationInvitationService::class)->finalizeGameTrust($event->eventId);
        // Keep the identity -> event -> invitation lock order; do not acquire
        // trust locks inside a sporting writer's event/game transaction.
        if (DB::transactionLevel() > 0) {
            DB::afterCommit($finalize);
        } else {
            $finalize();
        }
    }
}
