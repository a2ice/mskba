<?php

namespace App\Modules\VenueIntegration\Application\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/** Project raw provider intervals onto an independent native booking grid. */
final class FindSportGrid
{
    public static function supportsStep(int $minutes): bool
    {
        return $minutes >= 5 && $minutes <= 240 && 1440 % $minutes === 0;
    }

    /** @return array{status: string, price_minor: ?int} */
    public static function project(Collection $slots, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $cursor = $start->getTimestamp();
        $until = $end->getTimestamp();
        $status = 'available';
        $price = 0;
        $priced = true;

        foreach ($slots as $slot) {
            $from = $slot->starts_at->getTimestamp();
            $to = $slot->ends_at->getTimestamp();
            if ($to <= $cursor) {
                continue;
            }
            if ($from >= $until) {
                break;
            }
            if ($from > $cursor || ! $slot->day_complete || $slot->status === 'unknown') {
                return ['status' => 'unknown', 'price_minor' => null];
            }
            if ($slot->status === 'booked') {
                $status = 'booked';
            } elseif ($slot->status === 'unavailable' && $status !== 'booked') {
                $status = 'unavailable';
            }
            $stop = min($until, $to);
            if ($slot->price_minor === null) {
                $priced = false;
            } else {
                // Allocate a source price by cumulative boundaries, so splitting
                // a cell never creates or loses a kopeck.
                $duration = $to - $from;
                $price += intdiv($slot->price_minor * ($stop - $from), $duration)
                    - intdiv($slot->price_minor * ($cursor - $from), $duration);
            }
            $cursor = $stop;
            if ($cursor === $until) {
                return ['status' => $status, 'price_minor' => $priced ? $price : null];
            }
        }

        return ['status' => 'unknown', 'price_minor' => null];
    }
}
