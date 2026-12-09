<?php

namespace App\Modules\VenueBooking\Application\Services;

use App\Modules\Identity\Domain\Models\User;
use App\Modules\Venue\Domain\Models\Venue;
use App\Modules\Venue\Domain\Models\VenueCourt;
use App\Modules\VenueBooking\Domain\Models\RentalConversationChain;
use App\Modules\VenueBooking\Domain\Models\VenueBooking;
use App\Modules\VenueBooking\Domain\Models\VenueRentalPreRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/** Stage the new chain alongside legacy conversations. No public ACL or delivery yet. */
final readonly class RentalConversationChains
{
    public function __construct(private RentalConversationRouting $routing) {}

    /** Caller holds the venue lock and is creating a new booking. */
    public function recordBooking(VenueBooking $booking, Venue $venue, VenueCourt $court, User $customer): ?RentalConversationChain
    {
        if ($booking->pre_request_id !== null) {
            // Conversion and further proposals always refer to the inquiry's
            // original chain. Do not silently backfill a legacy conversation.
            return $this->forBooking($booking);
        }
        // Preserve the verified-contact-only legacy submission contract.
        if (! $customer->isConfirmed()) {
            return null;
        }

        return $this->record(['venue_booking_id' => $booking->id], $venue, $court, $customer);
    }

    /** Caller holds the venue lock and is creating a new inquiry. */
    public function recordInquiry(VenueRentalPreRequest $pre, Venue $venue, VenueCourt $court, User $customer): RentalConversationChain
    {
        return $this->record(['pre_request_id' => $pre->id], $venue, $court, $customer);
    }

    public function recordExternalClaim(\App\Modules\VenueBooking\Domain\Models\VenueExternalRentalClaim $claim, Venue $venue, VenueCourt $court, User $customer): RentalConversationChain
    {
        return $this->record(['external_claim_id' => $claim->id], $venue, $court, $customer);
    }

    public function forBooking(VenueBooking $booking): ?RentalConversationChain
    {
        return RentalConversationChain::query()->where($booking->pre_request_id === null
            ? ['venue_booking_id' => $booking->id]
            : ['pre_request_id' => $booking->pre_request_id])->first();
    }

    private function record(array $root, Venue $venue, VenueCourt $court, User $customer): RentalConversationChain
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Rental chain must be created within the request transaction.');
        }
        $existing = RentalConversationChain::query()->where($root)->first();
        if ($existing !== null) {
            return $existing;
        }

        $plan = isset($root['external_claim_id'])
            ? $this->routing->initialExternalClaim($venue, $customer)
            : $this->routing->plan($venue, $court, $customer, inquiry: isset($root['pre_request_id']));
        if (isset($root['external_claim_id'])) {
            abort_unless($plan['ready'], 503, 'Нет доступного представителя MSKBA. Попробуйте позже.');
        }
        $chain = RentalConversationChain::query()->create([
            ...$root,
            'public_id' => (string) Str::uuid(),
            'nodes' => $plan['nodes'],
            'ready' => $plan['ready'],
        ]);

        foreach ($plan['edges'] as $position => $edge) {
            $chain->edges()->create([
                'public_id' => (string) Str::uuid(),
                'position' => $position + 1,
                'from_role' => $edge['from'],
                'to_role' => $edge['to'],
            ]);
        }

        return $chain;
    }
}
