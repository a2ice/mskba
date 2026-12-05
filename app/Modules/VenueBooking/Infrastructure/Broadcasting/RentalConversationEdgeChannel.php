<?php

namespace App\Modules\VenueBooking\Infrastructure\Broadcasting;

use App\Modules\Identity\Domain\Models\User;
use App\Modules\VenueBooking\Application\Services\RentalConversationAccess;
use App\Modules\VenueBooking\Domain\Models\RentalConversationEdge;
use Illuminate\Support\Str;

final readonly class RentalConversationEdgeChannel
{
    public function __construct(private RentalConversationAccess $access) {}

    public function join(User $user, string $publicId, string $userId): bool
    {
        if (! config('features.venue_rental.private_conversations')
            || ! config('features.venue_rental.rental_flow')
            || ! config('features.venue_rental.conversations')
            || ! Str::isUuid($publicId)
            || (string) $user->canonical()->id !== $userId) {
            return false;
        }

        $edge = RentalConversationEdge::query()->where('public_id', $publicId)->first();

        return $edge !== null && $this->access->side($edge, $user) !== null;
    }
}
