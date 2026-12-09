<?php

namespace App\Modules\Venue\Application\Services;

use App\Modules\Venue\Domain\Models\Venue;
use App\Modules\Venue\Domain\Models\VenueCourt;
use App\Modules\VenueBooking\Domain\Models\VenueBookingPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/** The venue selects whether native working hours are bookable by default or require occupancy evidence. */
final class RentalOccupancyEvidence
{
    public function required(Venue $venue, VenueCourt $court, ?VenueBookingPolicy $policy, bool $hasActiveImport, bool $hoursKnown = true): bool
    {
        return $court->rental_enabled !== false
            && $policy?->is_enabled === true
            && ! $hasActiveImport
            && ($venue->occupancy_requires_confirmation || ! $hoursKnown);
    }

    /**
     * Return the complement of the union of recorded fact ranges.
     * Each gap has unknown occupancy, not booked or closed.
     *
     * @return list<array{start:int,end:int}>
     */
    public function gaps(Collection $rows, int $from = 0, int $to = 1440): array
    {
        if ($from < 0 || $to > 1440 || $from >= $to) {
            throw new InvalidArgumentException('Некорректный диапазон занятости.');
        }
        $cursor = $from;
        $gaps = [];
        foreach ($rows->sortBy('start_minute') as $row) {
            $start = max($from, (int) $row->start_minute);
            $end = min($to, (int) $row->end_minute);
            if ($end <= $start || $end <= $cursor) {
                continue;
            }
            if ($start > $cursor) {
                $gaps[] = ['start' => $cursor, 'end' => $start];
            }
            $cursor = max($cursor, $end);
        }
        if ($cursor < $to) {
            $gaps[] = ['start' => $cursor, 'end' => $to];
        }
        return $gaps;
    }

    public function assertConfirmedFree(Collection $rows, CarbonImmutable $start, CarbonImmutable $end): void
    {
        // Current manual facts are wall-clock minutes; refuse ambiguous DST
        // dates rather than accidentally confirming the other fold.
        if ($start->startOfDay()->addDay()->getTimestamp() - $start->startOfDay()->getTimestamp() !== 86400) {
            throw new InvalidArgumentException('Занятость выбранного времени требует уточнения.');
        }
        $from = $start->hour * 60 + $start->minute;
        $to = $end->isSameDay($start)
            ? $end->hour * 60 + $end->minute + (($end->second || $end->microsecond) ? 1 : 0)
            : 1440;
        if ($to <= $from || $to > 1440 || $end->gt($start->startOfDay()->addDay())) {
            throw new InvalidArgumentException('Занятость выбранного времени требует уточнения.');
        }

        $overlap = $rows->filter(fn ($row) => $row->start_minute < $to && $row->end_minute > $from);
        if ($overlap->contains(fn ($row) => $row->status !== 'available')
            || $this->gaps($overlap, $from, $to) !== []) {
            throw new InvalidArgumentException('Занятость выбранного времени требует уточнения.');
        }
    }
}
