<?php

namespace App\Modules\VenueBooking\Infrastructure\Jobs;

use App\Modules\VenueBooking\Application\Services\RentalConversationAccess;
use App\Modules\VenueBooking\Domain\Models\RentalConversationEdge;
use App\Modules\VenueBooking\Infrastructure\Broadcasting\RentalConversationChangedBroadcast;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class PublishRentalConversationChange implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public readonly int $edgeId, public readonly ?int $readerId = null) {}

    public function handle(RentalConversationAccess $access): void
    {
        if (! config('features.venue_rental.private_conversations')
            || ! config('features.venue_rental.rental_flow')
            || ! config('features.venue_rental.conversations')) {
            return;
        }

        $edge = RentalConversationEdge::query()->find($this->edgeId);
        if ($edge === null) {
            return;
        }

        // Re-evaluate the recipients at delivery, not at subscription time.
        // Old open sockets of a revoked participant receive no further events.
        $participants = $access->currentParticipants($edge);
        $ids = array_unique([...$participants['from'], ...$participants['to']]);

        foreach ($ids as $id) {
            if ($this->readerId !== null && $this->readerId !== (int) $id) {
                continue;
            }

            event(new RentalConversationChangedBroadcast($edge->public_id, (int) $id));
        }
    }
}
