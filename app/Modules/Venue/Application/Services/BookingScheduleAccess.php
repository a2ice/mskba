<?php

namespace App\Modules\Venue\Application\Services;

use App\Modules\Identity\Domain\Models\User;
use App\Modules\Venue\Domain\Enums\VenuePermissionEnum;
use App\Modules\Venue\Domain\Models\Venue;
use App\Modules\Venue\Domain\Models\VenueCourt;
use App\Support\Features\FeatureFlags;
use App\Support\Features\VenueRentalFeature;

final readonly class BookingScheduleAccess
{
    public function __construct(private VenueCommercialAccess $commercial, private FeatureFlags $features) {}

    /** Read access for booking operators, never a schedule mutation grant. */
    public function allows(User $user, Venue $venue, ?VenueCourt $court = null): bool
    {
        $user = $user->canonical();
        if (! $this->features->enabled(VenueRentalFeature::RENTAL_FLOW)
            || ! $venue->allowsOperationalChanges()
            || ! $user->isConfirmed() || $user->isBlocked() || $user->trashed() || $user->isAnonymized()
            || ($court !== null && ((int) $court->venue_id !== (int) $venue->id || $court->trashed()))) {
            return false;
        }

        return $court === null
            ? $this->commercial->allows($user, $venue, VenuePermissionEnum::VIEW_BOOKING_REQUESTS)
            : $this->commercial->allowsForCourt($user, $court, VenuePermissionEnum::VIEW_BOOKING_REQUESTS);
    }

    /** @return list<array{id: string, label: string}> */
    public function targets(User $user, Venue $venue): array
    {
        $targets = [];
        if ($this->allows($user, $venue)) {
            $targets[] = ['id' => '', 'label' => 'Площадка · общие параметры'];
        }
        foreach ($venue->courts as $court) {
            if ($this->allows($user, $venue, $court)) {
                $targets[] = ['id' => (string) $court->id, 'label' => $court->name];
            }
        }

        return $targets;
    }
}
