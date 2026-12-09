<?php

namespace App\Modules\VenueBooking\Application\Services;

use App\Modules\Identity\Domain\Models\User;
use App\Modules\Venue\Domain\Models\Venue;
use App\Modules\Venue\Domain\Models\VenueCourt;
use App\Modules\VenueBooking\Domain\Exceptions\VenueBookingTransitionException;
use App\Modules\VenueBooking\Domain\Models\RentalConversationEdge;
use App\Modules\VenueBooking\Domain\Models\VenueBooking;
use App\Modules\VenueBooking\Domain\Models\VenueRentalPreRequest;

/** Snapshot membership is necessary but never sufficient to access a private edge. */
final readonly class RentalConversationAccess
{
    public function __construct(private RentalConversationRouting $routing) {}

    /** @return array{from:list<int>,to:list<int>} */
    public function currentParticipants(RentalConversationEdge $reference): array
    {
        $edge = RentalConversationEdge::query()->with('chain')->findOrFail($reference->id);
        $chain = $edge->chain;
        $root = $chain->external_claim_id !== null
            ? \App\Modules\VenueBooking\Domain\Models\VenueExternalRentalClaim::query()->find($chain->external_claim_id)
            : ($chain->pre_request_id !== null
            ? VenueRentalPreRequest::query()->find($chain->pre_request_id)
            : VenueBooking::query()->where('flow', 'rental')->whereNull('pre_request_id')->find($chain->venue_booking_id));
        if ($root === null || $root->venue_court_id === null) {
            return ['from' => [], 'to' => []];
        }

        $venue = Venue::query()->find($root->venue_id);
        $court = VenueCourt::query()->where('venue_id', $root->venue_id)->find($root->venue_court_id);
        $customer = User::query()->find($root->requester_user_id);
        if ($venue === null || $court === null || $customer === null
            || ! $venue->allowsOperationalChanges() || $venue->canonical_venue_id !== null) {
            return ['from' => [], 'to' => []];
        }

        try {
            $current = $chain->external_claim_id !== null
                ? $this->routing->planExternalClaim($customer)['nodes']
                : $this->routing->plan($venue, $court, $customer)['nodes'];
        } catch (VenueBookingTransitionException) {
            return ['from' => [], 'to' => []];
        }

        $snapshot = array_column($chain->nodes, 'user_ids', 'role');
        $live = array_column($current, 'user_ids', 'role');

        // Do not add a replacement automatically to the old conversation.
        // Explicit handover will be a separate audited operation.
        $eligible = static fn (string $role): array => array_values(array_intersect(
            $snapshot[$role] ?? [], $live[$role] ?? [],
        ));

        return ['from' => $eligible($edge->from_role), 'to' => $eligible($edge->to_role)];
    }

    /** Return the side, not a global permission over all edges in the chain. */
    public function side(RentalConversationEdge $edge, User $reference): ?string
    {
        $user = User::query()->find($reference->id);
        if ($user === null || ! $user->isConfirmed() || $user->isBlocked() || $user->isAnonymized()) {
            return null;
        }
        $user = $user->canonical();
        if (! $user->isConfirmed() || $user->isBlocked() || $user->trashed() || $user->isAnonymized()) {
            return null;
        }
        $participants = $this->currentParticipants($edge);
        foreach (['from', 'to'] as $side) {
            if (in_array((int) $user->id, $participants[$side], true)) {
                return $side;
            }
        }

        return null;
    }

    public function assertCanRead(RentalConversationEdge $edge, User $user): string
    {
        return $this->side($edge, $user)
            ?? throw new VenueBookingTransitionException('Нет доступа к этому диалогу аренды.', 'RENTAL_CONVERSATION_FORBIDDEN');
    }
}
