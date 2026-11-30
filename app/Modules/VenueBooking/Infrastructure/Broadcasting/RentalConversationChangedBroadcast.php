<?php

namespace App\Modules\VenueBooking\Infrastructure\Broadcasting;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

/** Invalidation only: clients must refetch through the current HTTP ACL. */
final readonly class RentalConversationChangedBroadcast implements ShouldBroadcastNow
{
    public function __construct(public string $edgePublicId, public int $userId) {}

    public function broadcastOn(): array
    {
        return [
            new PrivateChannel('rental-conversations.'.$this->edgePublicId.'.'.$this->userId),
            new PrivateChannel('users.'.$this->userId),
        ];
    }

    public function broadcastAs(): string
    {
        return 'rental.conversation.changed';
    }

    public function broadcastWith(): array
    {
        return ['changed' => true];
    }
}
