<?php

namespace App\Modules\Venue\Application\Services;

use App\Modules\Event\Domain\Enums\VenueBookingScopeEnum;
use App\Modules\Event\Domain\Enums\VenueBookingStatusEnum;
use App\Modules\Venue\Domain\Enums\VenueOperationalStatusEnum;
use App\Modules\Venue\Domain\Models\Venue;
use App\Modules\Venue\Domain\Models\VenueCourt;
use App\Modules\VenueBooking\Application\Services\MinorAmountParser;
use App\Modules\VenueBooking\Application\Services\VenueSlotPricing;
use App\Modules\VenueBooking\Domain\Models\VenueBooking;
use App\Modules\VenueBooking\Domain\Models\VenueBookingPolicy;
use App\Modules\VenueIntegration\Application\Services\AppliedImportedCourtAvailability;
use App\Modules\VenueIntegration\Application\Services\FindSportOnDemandRefresh;
use App\Modules\VenueIntegration\Domain\Models\VenueCourtExternalScheduleImport;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/** Management read model, not an availability guarantee or a booking quote.
 * Never calls the external provider and never exposes booking identities.
 */
final readonly class ManagementScheduleProjection
{
    public function __construct(
        private EffectiveVenueHours $hours,
        private EffectiveCourtPolicy $policies,
        private VenueSlotPricing $pricing,
        private AppliedImportedCourtAvailability $imports,
        private MinorAmountParser $amounts,
        private ManualVenueHours $manual,
        private ManualCourtOccupancy $occupancy,
    ) {}

    public function read(Venue $venue, ?VenueCourt $court, string $from, string $to, bool $canEditHours, bool $canEditPrices): array
    {
        $venue->loadMissing('schedule.intervals', 'schedule.exceptions.intervals');
        $court?->loadMissing('schedule');
        $timezone = config('app.timezone');
        $first = CarbonImmutable::createFromFormat('!Y-m-d', $from, $timezone);
        $last = CarbonImmutable::createFromFormat('!Y-m-d', $to, $timezone);
        if ($first->gt($last) || $first->diffInDays($last) > 30) {
            throw ValidationException::withMessages(['to' => 'Выберите период не более 31 дня.']);
        }
        // The current grid represents wall-clock steps, not ambiguous DST folds.
        for ($date = $first; $date->lte($last); $date = $date->addDay()) {
            if ($date->addDay()->getTimestamp() - $date->getTimestamp() !== 86400) {
                throw ValidationException::withMessages(['from' => 'Период включает перевод часов. Выберите другой период.']);
            }
        }
        $policy = VenueBookingPolicy::query()->where('venue_id', $venue->id)->where('active_marker', true)->first();
        $effective = $court === null ? null : $this->policies->resolve($venue, $court, $policy);
        $step = (int) ($effective['time_step_minutes'] ?? $policy?->time_step_minutes ?? 30);
        if ($step < 5 || $step > 240 || 1440 % $step !== 0 || ($policy && ((int) $policy->time_step_minutes < 1 || $step % (int) $policy->time_step_minutes !== 0))) {
            throw ValidationException::withMessages(['court_id' => 'Шаг расписания несовместим с календарной сеткой.']);
        }
        $end = $last->addDay();
        $bookings = VenueBooking::query()->where('venue_id', $venue->id)
            ->when($court !== null, fn ($q) => $q->where(fn ($q) => $q->whereNull('venue_court_id')->orWhere('venue_court_id', $court->id)))
            ->whereIn('status', [...VenueBookingStatusEnum::occupyingValues(), VenueBookingStatusEnum::REQUESTED->value])
            ->where('starts_at', '<', $end->setTimezone(config('app.timezone', 'UTC')))
            ->where('ends_at', '>', $first->setTimezone(config('app.timezone', 'UTC')))
            ->orderBy('starts_at')->orderBy('id')->limit(2001)->get(['id', 'status', 'starts_at', 'ends_at']);
        if ($bookings->count() > 2000) {
            throw ValidationException::withMessages(['to' => 'Слишком много заявок. Сократите период.']);
        }
        // Venue-level hours affect every court. Until cross-court source
        // reconciliation is implemented, don't edit that shared layer where
        // a native external import exists (even if temporarily disabled).
        $sharedHoursProtected = $court === null && VenueCourtExternalScheduleImport::query()
            ->where('venue_id', $venue->id)->exists();
        $import = $court === null ? null : $this->imports->activeFor($court);
        $snapshot = $import?->snapshot;
        if ($snapshot !== null && $snapshot->timezone !== $timezone) {
            throw ValidationException::withMessages(['court_id' => 'Часовой пояс источника не совпадает с настройкой портала. Требуется сверка импорта.']);
        }
        $evidenceRequired = $court !== null && app(RentalOccupancyEvidence::class)->required($venue, $court, $policy, $import !== null);
        // Do not contradict imported occupancy, even while integration is disabled.
        $occupancyEditable = $court !== null && $canEditHours && ! VenueCourtExternalScheduleImport::query()
            ->where('venue_court_id', $court->id)->exists();
        $stale = $snapshot !== null && ($snapshot->isStale()
            || (config('venue_integrations.public_schedule_refresh_enabled', false)
                && $snapshot->observed_at->addSeconds(FindSportOnDemandRefresh::REFRESH_AFTER_SECONDS)->lessThan(now())));
        $external = $snapshot === null ? collect() : $snapshot->slots()
            ->where('starts_at', '<', $end->utc()->toIso8601String())
            ->where('ends_at', '>', $first->utc()->toIso8601String())
            ->orderBy('starts_at')->get(['starts_at','ends_at','status','day_complete']);
        $duration = (int) $first->diffInMinutes($end);
        $prices = [];
        if ($canEditPrices && $policy !== null) {
            $prepared = $this->pricing->prepare($venue, $court, $first->toDateString(), $end->toDateString());
            foreach (['whole' => VenueBookingScopeEnum::WHOLE, 'half' => VenueBookingScopeEnum::HALF_A] as $scope => $enum) {
                $prices[$scope] = $this->pricing->calculate($venue, $policy, $first, $duration, $enum, $court, $effective, true, $prepared);
            }
        }
        $parentManualDays = $this->manual->rowsForRange($venue, null, $from, $to);
        $courtManualDays = $court === null ? collect() : $this->manual->rowsForRange($venue, $court, $from, $to);
        $occupancyDays = $court === null ? collect() : $this->occupancy->rowsForRange($court, $from, $to);
        $days = [];
        $offset = 0;
        for ($date = $first; $date->lte($last); $date = $date->addDay()) {
            $dateKey = $date->toDateString();
            $parentRows = $parentManualDays->get($dateKey, collect());
            $courtRows = $courtManualDays->get($dateKey, collect());
            $openings = $this->hours->intervals($venue, $court, $date,
                preparedParentManual: $parentRows, preparedCourtManual: $courtRows);
            $baseOpenings = $this->hours->intervals($venue, $court, $date, true, false);
            $parentOpenings = $court === null ? null : $this->hours->intervals($venue, null, $date,
                preparedParentManual: $parentRows);
            $ownManual = $court === null ? $parentRows : $courtRows;
            $occupancyRows = $occupancyDays->get($dateKey, collect());
            $parentManual = $court === null ? collect() : $parentRows;

            $parentException = $venue->schedule?->exceptions->contains(fn ($row) => $row->date->toDateString() === $dateKey) ?? false;
            $ownSchedule = $court?->schedule !== null;
            $dayBookings = $bookings->filter(fn ($row) => $row->starts_at->lt($date->addDay()) && $row->ends_at->gt($date));
            $dayExternal = $external->filter(fn ($row) => $row->starts_at->lt($date->addDay()) && $row->ends_at->gt($date));
            $slots = [];
            for ($minute = 0; $minute < 1440; $minute += $step, $offset++) {
                $start = $date->addMinutes($minute);
                $finish = $start->addMinutes($step);
                $startClock = self::clock($minute);
                $endClock = self::clock($minute + $step);
                $overlaps = $dayBookings->filter(fn ($row) => $row->starts_at->lt($finish) && $row->ends_at->gt($start));
                $occupied = $overlaps->contains(fn ($row) => $row->status->occupiesVenue());
                $requested = $overlaps->contains(fn ($row) => $row->status === VenueBookingStatusEnum::REQUESTED);
                // Group only a single real booking covering the whole cell. Mixed
                // scopes, partial overlaps and anonymous occupancy facts are not a booking group.
                $groupBooking = $court !== null && $overlaps->count() === 1 && $occupied
                    && $overlaps->first()->starts_at->lte($start) && $overlaps->first()->ends_at->gte($finish)
                    ? $overlaps->first() : null;
                $groupKey = $groupBooking === null ? null : substr(hash_hmac('sha256',
                    'management|'.$venue->id.'|'.$court->id.'|'.$dateKey.'|'.$groupBooking->id, (string) config('app.key')), 0, 24);
                $operational = $court === null ? $venue->operational_status === VenueOperationalStatusEnum::ACTIVE : $effective['is_open'];
                $hoursOpen = $openings === null ? null : $openings->contains(fn ($row) =>
                    substr((string) $row->starts_at, 0, 5) <= $startClock
                    && VenueScheduleClock::end((string) $row->ends_at) >= $endClock);
                $ownRules = self::overridesFor($ownManual, $minute, $minute + $step);
                $parentRules = self::overridesFor($parentManual, $minute, $minute + $step);
                $hoursOverride = self::overrideState($ownRules, $minute, $minute + $step);
                $manualSource = $ownRules !== [] || ($parentRules !== [] && (! $ownSchedule
                    || collect($parentRules)->contains(fn ($row) => ! $row['is_open'])));
                $parentAllowsOpen = $court === null || $parentOpenings === null || $parentOpenings->contains(fn ($row) =>
                    substr((string) $row->starts_at, 0, 5) <= $startClock
                    && VenueScheduleClock::end((string) $row->ends_at) >= $endClock);
                $sourceParts = $dayExternal->filter(fn ($row) => $row->starts_at->lt($finish) && $row->ends_at->gt($start));
                $cellStale = $snapshot !== null && ($sourceParts->isEmpty() || $sourceParts->contains(fn ($row) => $snapshot->slotIsStale($row)));
                $externalState = $snapshot === null ? null : self::externalState($sourceParts, $start, $finish, $cellStale);
                $fact = $this->occupancy->project($occupancyRows, $minute, $minute + $step);
                $sourceObservations = $snapshot === null ? collect() : $sourceParts
                    ->map(fn ($row) => $snapshot->slotObservedAt($row)->utc()->toIso8601String());

                $status = match (true) {
                    $occupied || $externalState === 'booked' || $fact['status'] === 'booked' => 'booked',
                    $requested => 'requestable',
                    ! $operational => 'unavailable',
                    $snapshot !== null && $externalState === 'unknown' => 'unknown',
                    $externalState === 'unavailable' || $hoursOpen === false => 'unavailable',
                    $fact['status'] === 'unknown' => 'unknown',
                    $evidenceRequired && $fact['status'] !== 'available' => 'unknown',
                    $hoursOpen === null && $fact['status'] !== 'available' => 'unknown',
                    $court !== null && (bool) ($venue->occupancy_requires_confirmation ?? false) => 'requestable',
                    default => 'available',
                };
                $tariffs = [];
                foreach ($prices as $scope => $result) {
                    $source = $result['sources_per_step'][$offset];
                    $tariffs[$scope] = [
                        'minor' => $result['prices_per_step_minor'][$offset],
                        'level' => str_starts_with($source, 'venue_') ? 'venue' : 'court',
                        // Legacy native calendar rows may have been imported OR
                        // manually written. Never invent provenance from a date.
                        'source' => match ($source) {
                            'manual_date', 'manual_weekly' => 'manual',
                            'venue_calendar', 'court_calendar' => 'unknown',
                            default => 'configured',
                        },
                        'rule' => $source,
                    ];
                }
                $slots[] = [
                    'start' => $minute, 'end' => $minute + $step, 'status' => $status,
                    'booking_group_key' => $groupKey,
                    'hours_open' => $hoursOpen,
                    'hours_level' => $court === null ? 'venue' : ($ownRules !== [] ? ($parentAllowsOpen ? 'court' : 'mixed') : (! $ownSchedule ? 'venue' : ($parentException || $parentRules !== [] ? 'mixed' : 'court'))),
                    'hours_source' => $manualSource ? 'manual' : ($snapshot !== null || $openings === null ? 'unknown' : 'configured'),
                    'hours_override' => $hoursOverride,
                    'hours_editable' => $canEditHours && ! $sharedHoursProtected && $baseOpenings !== null,
                    'hours_open_allowed' => $parentAllowsOpen,
                    // Include exact slices in the optimistic version, even if
                    // two differently authored overrides look equally open.
                    'hours_rules' => $ownRules,
                    'parent_hours_rules' => $parentRules,
                    'external_status' => $externalState,
                    'external_stale' => $cellStale,
                    'occupancy_status' => $fact['status'] ?? ($evidenceRequired ? 'unknown' : null),
                    'occupancy_source' => $fact['facts'] !== [] ? 'manual' : ($snapshot !== null ? 'integration' : 'unknown'),
                    'occupancy_observed_at' => $fact['observed_at'] ?? $sourceObservations->min(),
                    'occupancy_facts' => $fact['facts'],
                    'occupancy_editable' => $occupancyEditable && $overlaps->isEmpty(),
                    'occupancy_free_allowed' => $operational && $hoursOpen !== false,

                    'protected' => $overlaps->isNotEmpty() || ($snapshot !== null && $externalState !== 'available'),
                    'protection' => $overlaps->isNotEmpty() ? 'booking' : ($snapshot !== null && $externalState !== 'available' ? 'external' : null),
                    'tariffs' => $tariffs,
                ];
            }
            $days[] = ['date' => $dateKey, 'slots' => $slots];
        }
        $result = [
            'venue_id' => $venue->id, 'court_id' => $court?->id, 'timezone' => $timezone,
            'from' => $from, 'to' => $to, 'step' => $step,
            'currency' => $canEditPrices ? $policy?->currency : null,
            'currency_exponent' => $canEditPrices && $policy ? $this->amounts->exponent($policy->currency) : null,
            'minimum_minutes' => $effective['minimum_duration_minutes'] ?? $policy?->minimum_duration_minutes,
            'maximum_minutes' => $effective['maximum_duration_minutes'] ?? $policy?->maximum_duration_minutes,
            'permissions' => ['hours' => $canEditHours, 'prices' => $canEditPrices && $policy !== null, 'occupancy' => $occupancyEditable],
            'shared_hours_protected' => $sharedHoursProtected,
            'occupancy_evidence_required' => $evidenceRequired,
            'integration' => $snapshot === null ? null : [
                'provider' => $snapshot->provider, 'first_date' => $import->first_date->toDateString(),
                'last_date' => $import->last_date->toDateString(),
                'observed_at' => $snapshot->observed_at->toIso8601String(), 'stale' => $stale,
            ],
            'days' => $days,
        ];
        return $result + ['version' => hash('sha256', json_encode($result, JSON_THROW_ON_ERROR))];
    }

    private static function overridesFor(Collection $rows, int $from, int $to): array
    {
        return $rows->filter(fn ($row) => $row->start_minute < $to && $row->end_minute > $from)
            ->map(fn ($row) => ['start' => max($from, (int) $row->start_minute),
                'end' => min($to, (int) $row->end_minute), 'is_open' => (bool) $row->is_open])
            ->values()->all();
    }

    private static function overrideState(array $rules, int $from, int $to): ?string
    {
        if ($rules === []) {
            return null;
        }
        $covered = array_sum(array_map(fn ($row) => $row['end'] - $row['start'], $rules));
        $states = array_unique(array_column($rules, 'is_open'), SORT_REGULAR);
        return $covered === $to - $from && count($states) === 1
            ? ($rules[0]['is_open'] ? 'open' : 'closed') : 'mixed';
    }

    private static function clock(int $minute): string
    {
        return sprintf('%02d:%02d', intdiv($minute, 60), $minute % 60);
    }

    /** Require complete continuous coverage; no interpolation of missing slots. */
    private static function externalState(Collection $rows, CarbonImmutable $start, CarbonImmutable $end, bool $stale): string
    {
        if ($rows->contains(fn ($row) => $row->status === 'booked' && $row->ends_at->gt($start) && $row->starts_at->lt($end))) {
            return 'booked';
        }
        $cursor = $start;
        $unavailable = false;
        foreach ($rows as $row) {
            if ($row->ends_at->lte($start) || $row->starts_at->gte($end)) {
                continue;
            }
            if ($row->starts_at->gt($cursor) || ! $row->day_complete || ! in_array($row->status, ['available','unavailable'], true)) {
                return 'unknown';
            }
            $unavailable = $unavailable || $row->status === 'unavailable';
            if ($row->ends_at->gt($cursor)) {
                $cursor = $row->ends_at;
            }
        }
        return $stale || $cursor->lt($end) ? 'unknown' : ($unavailable ? 'unavailable' : 'available');
    }
}
