<?php

namespace App\Modules\VenueIntegration\Application\Services;

use App\Modules\Venue\Domain\Models\VenueCourt;
use App\Modules\VenueIntegration\Domain\Models\ExternalAvailabilitySlot;
use App\Modules\VenueIntegration\Domain\Models\VenueCourtExternalScheduleImport;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * Active imported FindSport occupancy for the corresponding MSKBA court.
 * A missing or stale slot is not a free booking; no fake events are created.
 */
final class AppliedImportedCourtAvailability
{
    public function activeFor(VenueCourt $court): ?VenueCourtExternalScheduleImport
    {
        // Disabling Campus network/import must not erase already imported occupancy.
        return VenueCourtExternalScheduleImport::query()
            ->when(! config('venue_integrations.apply_findsport_native_enabled', false),
                fn ($query) => $query->whereHas('snapshot', fn ($snapshot) => $snapshot->where('provider', 'Campus')))
            ->where('venue_court_id', $court->id)
            ->where('venue_id', $court->venue_id)
            ->with('snapshot')
            ->first();
    }

    /**
     * Legacy imported exceptions encode free rental runs, not opening hours.
     * Recognize only exact matches to the applied snapshot; manual exceptions
     * that differ from that evidence must remain authoritative.
     *
     * @return list<string>
     */
    public function informationalExceptionDates(VenueCourt $court): array
    {
        $import = $this->activeFor($court);
        $exceptions = collect($court->schedule?->exceptions ?? [])->groupBy('date');
        if ($import === null || $exceptions->isEmpty() || ! $import->snapshot?->complete
            || $import->snapshot->timezone !== config('app.timezone')) {
            return [];
        }

        return $import->snapshot->slots()->orderBy('starts_at')->get()
            ->groupBy(fn ($slot) => $slot->local_date->toDateString())
            ->filter(fn ($rows, $date) => $rows->isNotEmpty()
                && $rows->every(fn ($row) => $row->day_complete)
                && $exceptions->get($date, collect())->values()->all()
                    == ScopedFindSportReconciliation::importedExceptions($date, $rows))
            ->keys()->all();
    }

    private function assertPortalTimezone(VenueCourtExternalScheduleImport $import): void
    {
        if ($import->snapshot->timezone !== config('app.timezone')) {
            throw new InvalidArgumentException('Часовой пояс источника не совпадает с настройкой портала. Требуется сверка импорта.');
        }
    }

    /** @return Collection<int, ExternalAvailabilitySlot> */
    public function blockingSlots(
        VenueCourtExternalScheduleImport $import,
        CarbonImmutable $startsAt,
        CarbonImmutable $endsAt,
    ): Collection {
        $this->assertPortalTimezone($import);

        return $import->snapshot->slots()
            ->where('starts_at', '<', $endsAt->utc()->toIso8601String())
            ->where('ends_at', '>', $startsAt->utc()->toIso8601String())
            ->where('status', '!=', 'available')
            ->orderBy('starts_at')
            ->get();
    }

    /**
     * Imported court exceptions describe free runs, not opening hours.
     * Diagnose blocked time only when the source covers the entire selection;
     * otherwise the caller still decides whether it is outside working hours.
     */
    public function assertNotBlockedWithinCoverage(
        VenueCourt $court,
        CarbonImmutable $startsAt,
        CarbonImmutable $endsAt,
    ): void {
        $import = $this->activeFor($court);
        if ($import === null) {
            return;
        }

        $this->assertPortalTimezone($import);
        $cursor = $startsAt->utc();
        $end = $endsAt->utc();
        $slots = $import->snapshot->slots()
            ->where('starts_at', '<', $end->toIso8601String())
            ->where('ends_at', '>', $cursor->toIso8601String())
            ->orderBy('starts_at')
            ->get();

        $booked = false;
        $allBooked = true;
        $unavailable = false;
        foreach ($slots as $slot) {
            if ($slot->starts_at->greaterThan($cursor) || ! $slot->day_complete) {
                return;
            }
            $booked = $booked || $slot->status === 'booked';
            $allBooked = $allBooked && $slot->status === 'booked';
            $unavailable = $unavailable || $slot->status !== 'available';
            if ($slot->ends_at->greaterThan($cursor)) {
                $cursor = $slot->ends_at->utc();
            }
            if ($cursor->greaterThanOrEqualTo($end)) {
                break;
            }
        }

        if ($cursor->lessThan($end) || ! $unavailable) {
            return;
        }

        $this->assertFreshSlots($import, $slots, now());

        throw new InvalidArgumentException($booked
            ? ($allBooked ? 'Выбранное время уже занято.' : 'Выбранное время уже занято частично.')
            : "Выбранное время недоступно по расписанию {$import->snapshot->provider}.");
    }

    /** Missing, incomplete or stale coverage is not proof of freedom.
     * An inquiry may ask about missing data but cannot bypass a recorded
     * booked/unavailable interval, even if other parts lack coverage.
     */
    public function assertInquiryNotBlocked(VenueCourt $court, CarbonImmutable $startsAt, CarbonImmutable $endsAt): void
    {
        $import = $this->activeFor($court);
        if ($import !== null) {
            $this->assertPortalTimezone($import);
        }
        if ($import !== null && $import->snapshot->slots()
            ->where('starts_at', '<', $endsAt->utc()->toIso8601String())
            ->where('ends_at', '>', $startsAt->utc()->toIso8601String())
            ->whereIn('status', ['booked', 'unavailable'])->exists()) {
            throw new InvalidArgumentException('Выбранное время занято или недоступно по данным интеграции.');
        }
    }

    private function assertFreshSlots(VenueCourtExternalScheduleImport $import, Collection $slots, CarbonInterface $reference): void
    {
        foreach ($slots as $slot) {
            if ($import->snapshot->slotIsStale($slot, $reference)) {
                throw new InvalidArgumentException('Требуется обновление расписания');
            }
        }
    }

    public function assertAvailable(
        VenueCourt $court,
        CarbonImmutable $startsAt,
        CarbonImmutable $endsAt,
        ?CarbonInterface $asOf = null,
    ): void {
        $import = $this->activeFor($court);
        if ($import === null) {
            return;
        }

        $snapshot = $import->snapshot;


        $this->assertPortalTimezone($import);
        $cursor = $startsAt->utc();
        $end = $endsAt->utc();
        $slots = $snapshot->slots()
            ->where('starts_at', '<', $end->toIso8601String())
            ->where('ends_at', '>', $cursor->toIso8601String())
            ->orderBy('starts_at')
            ->get();

        $this->assertFreshSlots($import, $slots, $asOf ?? now());
        // Preserve the historic error for a wholly missing stale selection.
        if ($slots->isEmpty() && $snapshot->isStale($asOf ?? now())) {
            throw new InvalidArgumentException('Требуется обновление расписания');
        }

        foreach ($slots as $slot) {
            $from = $slot->starts_at->utc();
            $until = $slot->ends_at->utc();

            if ($from->greaterThan($cursor)) {
                throw new InvalidArgumentException("Для выбранного времени нет полного расписания {$import->snapshot->provider}.");
            }
            if ($slot->status !== 'available' || ! $slot->day_complete) {
                throw new InvalidArgumentException("Выбранное время занято или недоступно по расписанию {$import->snapshot->provider}.");
            }
            if ($until->greaterThan($cursor)) {
                $cursor = $until;
            }
            if ($cursor->greaterThanOrEqualTo($end)) {
                return;
            }
        }

        throw new InvalidArgumentException("Для выбранного времени нет полного расписания {$import->snapshot->provider}.");
    }
}
