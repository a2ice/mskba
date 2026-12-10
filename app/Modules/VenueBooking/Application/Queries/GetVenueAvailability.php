<?php

namespace App\Modules\VenueBooking\Application\Queries;

use App\Modules\Event\Domain\Enums\VenueBookingStatusEnum;
use App\Modules\Event\Domain\Enums\VenueBookingScopeEnum;
use App\Modules\Venue\Domain\Models\Venue;
use App\Modules\Venue\Application\Services\ManualCourtOccupancy;
use App\Modules\Venue\Application\Services\RentalOccupancyEvidence;
use App\Modules\VenueBooking\Domain\Models\VenueBookingPolicy;
use App\Modules\Venue\Domain\Models\VenueCourt;
use App\Modules\VenueBooking\Domain\Models\VenueBooking;
use App\Modules\VenueIntegration\Application\Services\AppliedImportedCourtAvailability;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

final class GetVenueAvailability
{
    public function __construct(private readonly AppliedImportedCourtAvailability $importedAvailability, private readonly ManualCourtOccupancy $occupancy) {}

    /** @return array<string, mixed> */
    public function handle(
        Venue $venue,
        CarbonImmutable $from,
        CarbonImmutable $to,
        ?VenueCourt $court = null,
        VenueBookingScopeEnum $scope = VenueBookingScopeEnum::WHOLE,
    ): array {
        if ($to->lessThanOrEqualTo($from) || $from->diffInDays($to) > 31) {
            throw new InvalidArgumentException('Диапазон доступности должен быть положительным и не превышать 31 день.');
        }

        $court ??= $venue->primaryCourt()->first() ?? $venue->courts()->first();
        if ($court === null || $court->venue_id !== $venue->id || $court->trashed()) {
            throw new InvalidArgumentException('Выбранный зал недоступен.');
        }

        $busy = VenueBooking::query()
            ->where('venue_id', $venue->id)
            ->where(function ($query) use ($court): void {
                // A nullable court is a legacy/ambiguous reservation and stays conservative.
                $query->whereNull('venue_court_id')->orWhere('venue_court_id', $court->id);
            })
            ->whereIn('status', VenueBookingStatusEnum::occupyingValues())
            ->where(fn ($query) => $query->whereNull('scope')->orWhereIn('scope', $scope->conflictingValues()))
            ->where('starts_at', '<', $to->setTimezone(config('app.timezone')))
            ->where('ends_at', '>', $from->setTimezone(config('app.timezone')))
            ->orderBy('starts_at')
            ->limit(500)
            ->get(['public_id', 'venue_court_id', 'scope', 'starts_at', 'ends_at', 'optimistic_version', 'updated_at']);

        $applied = $this->importedAvailability->activeFor($court);
        $importedBlocks = $applied === null ? collect()
            : $this->importedAvailability->blockingSlots($applied, $from, $to);
        $busyRows = $busy->map(fn (VenueBooking $booking): array => [
            'scope' => $booking->scope?->value,
            'starts_at' => $booking->starts_at->utc()->toIso8601String(),
            'ends_at' => $booking->ends_at->utc()->toIso8601String(),
            'version' => $booking->optimistic_version,
        ])->all();
        foreach ($importedBlocks as $blocked) {
            $busyRows[] = [
                'scope' => 'whole',
                'starts_at' => $blocked->starts_at->utc()->toIso8601String(),
                'ends_at' => $blocked->ends_at->utc()->toIso8601String(),
                'version' => $applied->external_availability_snapshot_id,
                'source' => strtolower($applied->snapshot->provider),
                'status' => $blocked->status,
            ];
        }

        $timezone = config('app.timezone');
        $policy = VenueBookingPolicy::query()->where('venue_id', $venue->id)->where('active_marker', true)->first();
        $evidence = app(RentalOccupancyEvidence::class);
        $evidenceRequired = $evidence->required($venue, $court, $policy, $applied !== null);
        for ($day = $from->setTimezone($timezone)->startOfDay(); $day->lt($to); $day = $day->addDay()) {
            $facts = $this->occupancy->rows($court, $day->toDateString());
            // Unknown working hours remain conservative even in direct-booking mode.
            $dayRequiresEvidence = $evidenceRequired || ($applied === null && $policy?->is_enabled === true
                && $court->rental_enabled !== false
                && app(\App\Modules\Venue\Application\Services\EffectiveVenueHours::class)->intervals($venue, $court, $day) === null);
            if ($dayRequiresEvidence) {
                $nextDay = $day->addDay();
                $normalDay = $nextDay->getTimestamp() - $day->getTimestamp() === 86400;
                $gaps = $normalDay ? $evidence->gaps($facts) : [['start' => 0, 'end' => 1440]];
                foreach ($gaps as $gap) {
                    $start = $normalDay ? $day->addMinutes($gap['start']) : $day;
                    $end = $normalDay ? $day->addMinutes($gap['end']) : $nextDay;
                    $start = $start->lt($from) ? $from : $start;
                    $end = $end->gt($to) ? $to : $end;
                    if ($start->lt($end)) {
                        $busyRows[] = ['scope' => 'whole', 'starts_at' => $start->utc()->toIso8601String(),
                            'ends_at' => $end->utc()->toIso8601String(), 'source' => 'undetermined', 'status' => 'unknown'];
                    }
                }
            }
            foreach ($facts as $fact) {
                if (! in_array($fact->status, ['booked', 'unknown'], true)) {
                    continue;
                }
                $start = $day->addMinutes((int) $fact->start_minute);
                $end = $day->addMinutes((int) $fact->end_minute);
                if ($start->gte($to) || $end->lte($from)) {
                    continue;
                }
                $busyRows[] = ['scope' => 'whole', 'starts_at' => $start->utc()->toIso8601String(),
                    'ends_at' => $end->utc()->toIso8601String(), 'source' => 'manual', 'status' => $fact->status];
            }
        }

        $bookingVersion = $busy->max('updated_at');
        $importVersion = $applied?->applied_at;
        $projectionVersion = $bookingVersion !== null
            && ($importVersion === null || $bookingVersion->greaterThan($importVersion))
            ? $bookingVersion : $importVersion;

        return [
            'venue_id' => $venue->id,
            'venue_court_id' => $court->id,
            'venue_court_name' => $court->name,
            'from' => $from->utc()->toIso8601String(),
            'to' => $to->utc()->toIso8601String(),
            'projection_version' => $projectionVersion?->utc()->toIso8601String(),
            'external_snapshot_id' => $applied?->external_availability_snapshot_id,
            'external_stale' => $applied?->snapshot?->isStale() ?? false,
            'occupancy_evidence_required' => $evidenceRequired,
            'busy' => $busyRows,
        ];
    }
}
