<?php

namespace App\Modules\Venue\Application\Services;

use App\Modules\Venue\Domain\Models\Venue;
use App\Modules\Venue\Domain\Models\VenueCourt;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Missing court override inherits the live parent schedule (no snapshot).
 * A parent-wide closure, including an explicitly closed day, always wins.
 */
final class EffectiveVenueHours
{
    public function __construct(private readonly ManualVenueHours $manual) {}

    /** @return Collection<int, object>|null Null means opening hours are unrestricted/unknown. */
    public function intervals(Venue $venue, ?VenueCourt $court, CarbonInterface $date, bool $includeExceptions = true, bool $includeManual = true, bool $ignoreImportedCourtException = false, ?Collection $preparedParentManual = null, ?Collection $preparedCourtManual = null): ?Collection
    {
        $parent = $venue->relationLoaded('schedule') ? $venue->schedule
            : $venue->schedule()->with(['intervals', 'exceptions.intervals'])->first();

        $parentException = $includeExceptions ? $parent?->exceptions->first(
            fn ($item): bool => $item->date->toDateString() === $date->toDateString()
        ) : null;
        $parentHasHours = $parent?->intervals->isNotEmpty() ?? false;
        $parentControlsDate = $parentHasHours || $parentException !== null;
        $parentIntervals = $parentException !== null
            ? $parentException->intervals->values()
            : $parent?->intervals->where('day_of_week', $date->dayOfWeekIso)->values();
        // A stored 00:00 ending is the *exclusive* end of the current day.
        // Project 24:00 for availability and intersection calculations, never
        // as the database value or a value in an HTML time picker.
        $parentIntervals = $parentIntervals === null ? collect() : $this->intervalObjects($parentIntervals);
        if ($parentException?->is_closed) {
            $parentIntervals = collect();
        }
        $baseParentClosed = $parentControlsDate && $parentIntervals->isEmpty();
        $parentManual = $includeExceptions && $includeManual
            ? ($preparedParentManual ?? $this->manual->rows($venue, null, $date->toDateString())) : collect();
        if ($parentManual->isNotEmpty()) {
            $parentIntervals = $this->manual->compose($parentControlsDate ? $parentIntervals : null, $parentManual);
            $parentControlsDate = true;
        }


        // A day when the complex itself is closed cannot be reopened by a court.
        if ($parentControlsDate && $parentIntervals->isEmpty()) {
            return collect();
        }

        $courtSchedule = $court === null ? null : ($court->relationLoaded('schedule')
            ? $court->schedule : $court->schedule()->first());

        $courtManual = $court !== null && $includeExceptions && $includeManual
            ? ($preparedCourtManual ?? $this->manual->rows($venue, $court, $date->toDateString())) : collect();
        if ($courtSchedule === null) {
            $base = $parentControlsDate ? $parentIntervals : null;
            return $this->manual->compose($base, $courtManual, $base);
        }

        $dateString = $date->toDateString();
        $exceptionRows = collect($includeExceptions && ! $ignoreImportedCourtException ? ($courtSchedule->exceptions ?? []) : [])
            ->filter(fn ($row): bool => ($row['date'] ?? null) === $dateString);
        if ($exceptionRows->isNotEmpty()
            && $exceptionRows->contains(fn ($row): bool => (bool) ($row['is_closed'] ?? false))) {
            $exceptionRows = collect();
            $ownClosed = true;
        }

        $weekly = collect($courtSchedule->weekly_intervals ?? [])
            ->filter(fn ($row): bool => (int) ($row['day_of_week'] ?? 0) === $date->dayOfWeekIso);
        $ownIntervals = isset($ownClosed) ? collect() : $this->intervalObjects($exceptionRows->isNotEmpty() ? $exceptionRows : $weekly);
        $ownIntervals = $this->manual->compose($ownIntervals, $courtManual, $parentControlsDate ? $parentIntervals : null);

        // A shortened parent-wide exception also restricts court-specific hours.
        if ($parentException !== null || $baseParentClosed) {
            $intersection = collect();
            foreach ($ownIntervals as $ownInterval) {
                foreach ($parentIntervals as $parentInterval) {
                    $start = max(substr((string) $ownInterval->starts_at, 0, 5),
                        substr((string) $parentInterval->starts_at, 0, 5));
                    $end = min(substr((string) $ownInterval->ends_at, 0, 5),
                        substr((string) $parentInterval->ends_at, 0, 5));
                    if ($start < $end) {
                        $intersection->push((object) ['starts_at' => $start, 'ends_at' => $end]);
                    }
                }
            }

            $ownIntervals = $intersection->sortBy('starts_at')->values();
        }

        // A venue-level manual closure restricts even legacy independent court hours.
        return $this->manual->compose($ownIntervals, $parentManual->filter(fn ($row) => ! (bool) $row->is_open));
    }

    public function isException(Venue $venue, ?VenueCourt $court, CarbonInterface $date, bool $ignoreImportedCourtException = false): bool
    {
        $parent = $venue->relationLoaded('schedule') ? $venue->schedule
            : $venue->schedule()->with('exceptions')->first();
        $dateString = $date->toDateString();

        return $this->manual->rows($venue, null, $dateString)->isNotEmpty()
            || ($court !== null && $this->manual->rows($venue, $court, $dateString)->isNotEmpty())
            || ($parent?->exceptions->contains(
            fn ($item): bool => $item->date->toDateString() === $dateString
        ) ?? false) || ($court !== null && ! $ignoreImportedCourtException && collect(($court->schedule?->exceptions ?? []))
            ->contains(fn ($row): bool => ($row['date'] ?? null) === $dateString));
    }

    /** @return Collection<int, object> */
    private function intervalObjects(Collection $rows): Collection
    {
        return $rows
            ->filter(fn ($row): bool => ! empty($row['starts_at']) && ! empty($row['ends_at'])
                && VenueScheduleClock::isOrdered((string) $row['starts_at'], (string) $row['ends_at']))
            ->map(fn ($row): object => (object) [
                'starts_at' => $row['starts_at'],
                'ends_at' => VenueScheduleClock::end((string) $row['ends_at']),
            ])
            ->sortBy('starts_at')
            ->values();
    }
}
