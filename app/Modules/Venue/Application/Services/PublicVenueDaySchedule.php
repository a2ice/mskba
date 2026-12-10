<?php

namespace App\Modules\Venue\Application\Services;

use App\Modules\Venue\Domain\Models\Venue;
use App\Modules\Venue\Domain\Models\VenueCourt;
use App\Modules\VenueBooking\Application\Queries\GetVenueAvailability;
use App\Modules\VenueBooking\Application\Services\VenuePricingRuleEvaluator;
use App\Modules\VenueBooking\Application\Services\VenueCommissionCalculator;
use App\Modules\VenueBooking\Application\Services\VenueSlotPricing;
use App\Modules\Event\Domain\Enums\VenueBookingScopeEnum;
use App\Modules\Event\Domain\Enums\VenueBookingStatusEnum;
use App\Modules\Event\Domain\Enums\EventStatusEnum;
use App\Modules\Event\Domain\Enums\EventVisibilityEnum;
use App\Modules\Event\Domain\Enums\EventParticipantRoleEnum;
use App\Modules\Event\Domain\Enums\EventParticipantStatusEnum;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Identity\Domain\Models\Actor;
use App\Modules\Identity\Domain\Enums\UserSystemRoleEnum;
use App\Modules\VenueBooking\Application\Services\VenueBookingAuthorization;
use App\Modules\VenueBooking\Domain\Exceptions\VenueBookingTransitionException;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Event\Application\Services\EventIdentityParticipationService;
use App\Modules\VenueBooking\Domain\Models\VenueBooking;
use Illuminate\Support\Str;
use App\Modules\VenueBooking\Domain\Models\VenueBookingPolicy;
use App\Modules\VenueIntegration\Application\Services\AppliedImportedCourtAvailability;
use App\Modules\VenueIntegration\Application\Services\FindSportOnDemandRefresh;
use App\Modules\VenueIntegration\Application\Services\FindSportGrid;
use App\Modules\VenueIntegration\Application\Services\VisitScheduleRefresh;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * A day modal always renders current MSKBA availability; the applied
 * FindSport snapshot is a data source for that existing court schedule.
 */
final readonly class PublicVenueDaySchedule
{
    public function __construct(
        private EffectiveVenueHours $hours,
        private EffectiveCourtPolicy $policies,
        private AppliedImportedCourtAvailability $imports,
        private FindSportOnDemandRefresh $refresher,
        private GetVenueAvailability $availability,
        private VenuePricingRuleEvaluator $pricingRules,
        private VenueCommissionCalculator $commissions,
        private VenueSlotPricing $slotPricing,
        private EventIdentityParticipationService $eventParticipation,
        private VenueBookingAuthorization $bookingAuthorization,
    ) {}

    /** Configuration eligibility, independent of a particular day's free slots. */
    public function bookingEnabled(Venue $venue, VenueCourt $court, int $sourceMinimum = 0, ?VenueBookingPolicy $policy = null, VenueBookingScopeEnum $scope = VenueBookingScopeEnum::WHOLE): bool
    {
        $policy ??= VenueBookingPolicy::query()->where('venue_id', $venue->id)
            ->where('active_marker', true)->first();
        $effective = $this->policies->resolve($venue, $court, $policy);
        $step = (int) ($effective['time_step_minutes'] ?? 30);
        $minimum = max($step, (int) ($effective['minimum_duration_minutes'] ?? 60), $sourceMinimum);
        $maximum = (int) ($effective['maximum_duration_minutes'] ?? 480);

        return FindSportGrid::supportsStep($step)
            && config('features.venue_rental.rental_flow', false)
            && $policy !== null && $policy->is_enabled
            && (bool) $effective['rental_enabled']
            && $court->allowsScope($scope === VenueBookingScopeEnum::WHOLE)
            && $maximum >= $minimum
            && (int) $policy->time_step_minutes > 0
            && $step % (int) $policy->time_step_minutes === 0;
    }

    /** Display horizon follows the rental policy, not external snapshot coverage. */
    public function maximumDisplayDate(Venue $venue, VenueCourt $court, ?VenueBookingPolicy $policy = null): CarbonImmutable
    {
        $policy ??= VenueBookingPolicy::query()->where('venue_id', $venue->id)->where('active_marker', true)->first();
        $effective = $this->policies->resolve($venue, $court, $policy);
        // Informational display is at least 31 dates, independent of the
        // booking policy. Selection and inquiry still check the actual policy.
        $days = $policy?->is_enabled ? max(30, (int) ($effective['maximum_advance_days'] ?? 30)) : 30;

        return CarbonImmutable::now(config('app.timezone'))->startOfDay()->addDays(min(365, $days));
    }

    /** Reuse the visit queue when configured, never wait on another visitor's external fetch. */
    public function refreshForCourt(Venue $venue, VenueCourt $court): array
    {
        if (VisitScheduleRefresh::enabled() && config('queue.default') !== 'sync') {
            $state = app(VisitScheduleRefresh::class)->forVenue((int) $venue->id, (int) $court->id, true)[$court->id]['state'] ?? null;
            if ($state !== null) {
                return ['state' => $state, 'message' => match ($state) {
                    'updating' => 'Расписание обновляется в фоне.',
                    'failed' => 'Обновление пока недоступно, показаны последние сохранённые данные.',
                    default => null,
                }];
            }
        }

        return $this->refresher->forCourt($court);
    }

    /**
     * Only for a bounded read-only browsing request; the authoritative
     * single-day preview and write paths keep their independent reads.
     */
    public function prepareCalendarPricing(Venue $venue, VenueCourt $court, CarbonImmutable $first, CarbonImmutable $last): array
    {
        return [
            'tariffs' => $this->slotPricing->prepare($venue, $court, $first->toDateString(), $last->addDay()->toDateString()),
            'rules' => $this->pricingRules->prepare($venue, $court),
            'commissions' => $this->commissions->prepare($venue, $court),
        ];
    }

    /** @return array<string, mixed> */
    public function forDate(
        Venue $venue, VenueCourt $court, string $date,
        ?string $previewStart = null, ?int $previewDurationMinutes = null,
        ?User $viewer = null,
        ?Actor $viewerActor = null,
        bool $pricePreviewOnly = false,
        VenueBookingScopeEnum $scope = VenueBookingScopeEnum::WHOLE,
        ?array $refreshContext = null,
        ?array $calendarPricing = null,
    ): array
    {
        if ($court->venue_id !== $venue->id || $court->trashed()) {
            throw new InvalidArgumentException('Указанный зал не принадлежит площадке.');
        }
        $day = CarbonImmutable::createFromFormat('!Y-m-d', $date, config('app.timezone'));
        if ($day === false || $day->format('Y-m-d') !== $date) {
            throw new InvalidArgumentException('Некорректная дата.');
        }

        $today = CarbonImmutable::now(config('app.timezone'))->startOfDay();
        $policy = VenueBookingPolicy::query()->where('venue_id', $venue->id)
            ->where('active_marker', true)->first();
        if ($day->lessThan($today) || $day->greaterThan($this->maximumDisplayDate($venue, $court, $policy))) {
            throw new InvalidArgumentException('Дата за пределами доступного периода просмотра.');
        }

        if ($day->addDay()->getTimestamp() - $day->getTimestamp() !== 86400) {
            throw new InvalidArgumentException('Календарная дата включает перевод часов. Выберите другой день.');
        }
        $refresh = $refreshContext ?? $this->refreshForCourt($venue, $court);
        $import = $this->imports->activeFor($court);
        $snapshot = $import?->snapshot;
        $campusDirect = $snapshot?->provider === 'Campus';
        if ($snapshot !== null && $snapshot->timezone !== config('app.timezone')) {
            throw new InvalidArgumentException('Часовой пояс источника не совпадает с настройкой портала. Требуется сверка импорта.');
        }
        $stale = $snapshot !== null && ($snapshot->isStale()
            || (config('venue_integrations.public_schedule_refresh_enabled', false)
                && $snapshot->observed_at->lessThan(
                    now()->subSeconds(FindSportOnDemandRefresh::REFRESH_AFTER_SECONDS),
                )));
        $rangeStart = $day;
        $rangeEnd = $day->addDay();
        $projection = $this->availability->handle(
            $venue, $rangeStart->utc(), $rangeEnd->utc(), $court, $scope,
        );
        $busy = collect($projection['busy'] ?? [])->filter(static fn (array $entry): bool =>
            ($entry['scope'] ?? null) === null || in_array($entry['scope'], $scope->conflictingValues(), true));
        $busyBounds = $busy->reject(static fn (array $entry): bool =>
            isset($entry['source']) && ($entry['status'] ?? null) !== 'booked')
            ->map(static function (array $entry): ?array {
                try {
                    return [CarbonImmutable::parse($entry['starts_at'])->getTimestamp(),
                        CarbonImmutable::parse($entry['ends_at'])->getTimestamp()];
                } catch (\Throwable) {
                    return null;
                }
            });
        // Group only single, fully covering MSKBA-owned reservations, not
        // arbitrary adjacent imported busy cells. Never return private data.
        $bookings = VenueBooking::query()
            ->where('venue_id', $venue->id)
            ->where(function ($query) use ($court): void {
                $query->whereNull('venue_court_id')->orWhere('venue_court_id', $court->id);
            })
            ->whereIn('status', VenueBookingStatusEnum::occupyingValues())
            ->where(fn ($query) => $query->whereNull('scope')->orWhereIn('scope', $scope->conflictingValues()))
            ->where('starts_at', '<', $rangeEnd->setTimezone(config('app.timezone')))
            ->where('ends_at', '>', $rangeStart->setTimezone(config('app.timezone')))
            ->with([
                'event.organizerActor.user.profile',
                'event.participants',
                'requester',
                'eventIntent',
                'transitions' => fn ($query) => $query
                    ->where('to_status', VenueBookingStatusEnum::CONFIRMED->value)
                    ->with('actor'),
            ])
            ->orderBy('starts_at')
            ->limit(500)
            ->get();
        $linkedEvents = $bookings->isEmpty() ? collect() : Event::query()
            ->whereIn('booking_id', $bookings->pluck('id'))
            ->with(['organizerActor.user.profile', 'participants'])
            ->get()
            ->keyBy('booking_id');
        $effective = $this->policies->resolve($venue, $court, $policy);
        $step = (int) ($effective['time_step_minutes'] ?? 30);
        // The native calendar uses the configured rental step.
        $supportedStep = FindSportGrid::supportsStep($step);
        $step = $supportedStep ? $step : 30;
        $minimum = max($step, (int) ($effective['minimum_duration_minutes'] ?? 60), (int) ($snapshot?->minimum_minutes ?? 0));
        $maximum = (int) ($effective['maximum_duration_minutes'] ?? 480);
        $leadTime = (int) ($effective['minimum_lead_time_minutes'] ?? 0);
        $latestStart = CarbonImmutable::now(config('app.timezone'))->addDays((int) ($effective['maximum_advance_days'] ?? 90));
        $rentalEnabled = $this->bookingEnabled($venue, $court, (int) ($snapshot?->minimum_minutes ?? 0), $policy, $scope);
        // This is a read-only planning estimate, not a quote or a booking permission.
        $pricePreviewEnabled = $pricePreviewOnly && $supportedStep && $effective['is_open']
            && $court->allowsScope($scope === VenueBookingScopeEnum::WHOLE) && $maximum >= $minimum;
        $canSelect = $pricePreviewOnly ? $pricePreviewEnabled : $rentalEnabled;

        $intervals = $this->hours->intervals($venue, $court, $day);
        $occupancyService = app(ManualCourtOccupancy::class);
        $evidenceRequired = app(RentalOccupancyEvidence::class)->required($venue, $court, $policy, $import !== null, $intervals !== null);
        $occupancyTimezone = config('app.timezone');
        $occupancyDays = [];
        for ($localDay = $rangeStart->setTimezone($occupancyTimezone)->startOfDay();
            $localDay->lt($rangeEnd); $localDay = $localDay->addDay()) {
            $occupancyDays[$localDay->toDateString()] = $occupancyService->rows($court, $localDay->toDateString());
        }
        $inquiryHours = $snapshot === null ? $intervals : $this->hours->intervals($venue, null, $day);
        $manualClosures = $snapshot === null ? collect() : app(ManualVenueHours::class)
            ->rows($venue, $court, $date)->filter(fn ($row) => ! (bool) $row->is_open);

        $openings = ($intervals ?? collect())->map(static function (object $row) use ($snapshot): array {
            $endsAt = substr((string) $row->ends_at, 0, 5);
            // FindSport's native importer stores 23:59 as the HTML-time-safe
            // sentinel for an actual midnight close (24:00). Its last source
            // cell is 23:30–next-day 00:00, not 23:30–23:59.
            // Apply this only while an imported snapshot is active: ordinary
            // manually configured 23:59 closing times remain unchanged.
            if ($snapshot !== null && $endsAt === '23:59') {
                $endsAt = '24:00';
            }

            return [
                'from' => substr((string) $row->starts_at, 0, 5),
                'to' => $endsAt,
            ];
        })->values()->all();

        $sourceSlots = $snapshot === null ? collect() : $snapshot->slots()
            ->whereDate('local_date', $date)->orderBy('starts_at')->get();
        // Eloquent date casts are relatively expensive. Decode each raw
        // source interval once; keep its original row for the existing grid
        // projection and scoped observation freshness checks.
        $sourceBounds = $sourceSlots->map(static fn ($row): array => [
            'from' => $row->starts_at->getTimestamp(),
            'to' => $row->ends_at->getTimestamp(),
            'row' => $row,
        ]);
        // Fetch the whole native day in a single pricing resolution. This
        // includes inherited weekly and calendar tariff overrides exactly as
        // the authoritative booking quote does, without N queries per slot.
        $nativePrices = ! $campusDirect && $policy !== null && $supportedStep
            && (int) $policy->time_step_minutes > 0 && $step % (int) $policy->time_step_minutes === 0
            ? $this->slotPricing->calculate(
                $venue, $policy, $day, 1440, $scope, $court, $effective,
                prepared: $calendarPricing['tariffs'] ?? null,
            )['prices_per_step_minor']
            : null;

        $minMinute = $openings !== [] ? min(array_map(static fn ($i): int =>
            (int) substr($i['from'], 0, 2) * 60 + (int) substr($i['from'], 3, 2), $openings)) : 7 * 60;
        $maxMinute = $openings !== [] ? max(array_map(static fn ($i): int =>
            (int) substr($i['to'], 0, 2) * 60 + (int) substr($i['to'], 3, 2), $openings)) : 24 * 60;
        // Use the actual imported FindSport source coverage, not Basketpoint's
        // former 07:00–24:00 grid. Fully booked days can have no open runs:
        // their earlier booked slots must still be shown from 00:00 onwards.
        if ($sourceSlots->isNotEmpty()) {
            $firstSourceTime = $sourceSlots->first()->starts_at
                ->setTimezone(config('app.timezone'));
            $lastSourceEnd = $sourceSlots->last()->ends_at
                ->setTimezone(config('app.timezone'));
            $firstMinute = $firstSourceTime->hour * 60 + $firstSourceTime->minute;
            $lastMinute = $lastSourceEnd->toDateString() !== $date
                ? 1440 : $lastSourceEnd->hour * 60 + $lastSourceEnd->minute;
            $minMinute = min($minMinute, $firstMinute);
            $maxMinute = max($maxMinute, $lastMinute);
        }

        $startIndex = intdiv($minMinute, $step);
        $endIndex = (int) ceil($maxMinute / $step);
        $slots = [];
        $publicEventCache = [];
        $ruleContext = $calendarPricing['rules'] ?? null;
        $commissionContext = $calendarPricing['commissions'] ?? null;
        $publicLocationCards = null;
        $viewer = $viewer?->canonical();
        $viewerIdentityIds = $viewer?->identityIds() ?? [];
        $isSuperadmin = $viewer?->hasSystemRole(UserSystemRoleEnum::SUPERADMIN) ?? false;
        $canAttachOwned = !$pricePreviewOnly && config('features.venue_rental.booking_events') && $viewer !== null
            && $viewer->isConfirmed() && !$viewer->isBlocked() && !$viewer->trashed() && !$viewer->isAnonymized();
        $ownedExternalIds = $canAttachOwned && $bookings->isNotEmpty()
            ? \App\Modules\VenueBooking\Domain\Models\VenueExternalRentalRecord::query()->whereIn('venue_booking_id',$bookings->pluck('id'))
                ->where('renter_kind','user')->whereIn('renter_user_id',$viewerIdentityIds)->pluck('venue_booking_id')->map(fn ($id) => (int) $id)->all()
            : [];


        for ($index = $startIndex; $index < $endIndex; $index++) {
            $start = $day->addMinutes($index * $step);
            $end = $start->addMinutes($step);
            $startTime = $start->format('H:i');
            $endTime = $end->toDateString() === $date ? $end->format('H:i') : '24:00';
            $inHours = collect($openings)->contains(static fn (array $row): bool =>
                $startTime >= $row['from'] && $endTime <= $row['to']);

            $startTimestamp = $start->getTimestamp();
            $endTimestamp = $end->getTimestamp();
            $isBusy = $busyBounds->contains(static fn (?array $bounds): bool =>
                $bounds === null || ($bounds[0] < $endTimestamp && $bounds[1] > $startTimestamp));

            $sourceParts = $sourceBounds->filter(static fn (array $bounds): bool =>
                $bounds['from'] < $endTimestamp && $bounds['to'] > $startTimestamp)->pluck('row');
            $cellStale = $snapshot !== null && ($sourceParts->isEmpty() || $sourceParts->contains(fn ($row) => $snapshot->slotIsStale($row)));
            $priceMinor = 0;
            $status = $inHours ? 'available' : 'unavailable';
            if ($snapshot !== null) {
                $projected = FindSportGrid::project($sourceParts, $start, $end);
                if ($projected['status'] !== 'available') {
                    $status = $projected['status'];
                }
                if ($projected['price_minor'] !== null) {
                    // The native court calendar is authoritative after an import.
                    // It includes later manual edits and the venue minimum price,
                    // matching the booking quote instead of stale source prices.
                    $priceMinor = $campusDirect
                        ? ($scope === VenueBookingScopeEnum::WHOLE ? $projected['price_minor'] : null)
                        : ($nativePrices[$index] ?? ($scope === VenueBookingScopeEnum::WHOLE ? $projected['price_minor'] : null));
                } else {
                    $priceMinor = null;
                }
            } else {
                $column = $scope === VenueBookingScopeEnum::WHOLE ? 'whole_price_per_step_minor' : 'half_price_per_step_minor';
                $priceMinor = $nativePrices[$index]
                    ?? $court->{$column}
                    ?? $policy?->{$column};
                $priceMinor = $priceMinor === null ? null : (int) $priceMinor;
            }

            if ($isBusy) {
                $status = 'booked';
            } elseif (! $inHours && $status === 'available') {
                $status = 'unavailable';
            }
            if (! $isBusy && $snapshot === null && $intervals === null) {
                $status = 'unknown';
            }
            if (! $isBusy && ! $effective['is_open']) {
                $status = 'unavailable';
            }
            $factStates = [];
            for ($cursor = $start; $cursor->lt($end); $cursor = $boundary) {
                $local = $cursor->setTimezone($occupancyTimezone);
                $midnight = $local->startOfDay()->addDay();
                $boundary = $end->lt($midnight) ? $end : $midnight;
                $localEnd = $boundary->setTimezone($occupancyTimezone);
                $normalDay = $local->startOfDay()->addDay()->getTimestamp() - $local->startOfDay()->getTimestamp() === 86400;
                $localFrom = $local->hour * 60 + $local->minute;
                $localTo = $localEnd->isSameDay($local) ? $localEnd->hour * 60 + $localEnd->minute : 1440;
                if ($evidenceRequired && (! $normalDay || $localTo <= $localFrom)) {
                    $factStates[] = 'unknown';
                    continue;
                }
                $factStates[] = $occupancyService->project($occupancyDays[$local->toDateString()] ?? collect(),
                    $local->hour * 60 + $local->minute,
                    $localEnd->isSameDay($local) ? $localEnd->hour * 60 + $localEnd->minute : 1440)['status'];
            }
            $fact = ['status' => in_array('booked', $factStates, true) ? 'booked'
                : (in_array('unknown', $factStates, true) ? 'unknown'
                    : (count(array_filter($factStates, fn ($state) => $state === 'available')) === count($factStates) ? 'available' : null))];
            if ($fact['status'] === 'booked') {
                $status = 'booked';
                $isBusy = true;
            } elseif (! $isBusy && $effective['is_open'] && $status !== 'unavailable') {
                if ($fact['status'] === 'unknown' || ($evidenceRequired && $fact['status'] !== 'available')) {
                    $status = 'unknown';
                } elseif ($fact['status'] === 'available' && $snapshot === null && ($inHours || $intervals === null)) {
                    $status = 'available';
                }
            }

            // A zero tariff for a paid court is undefined, not free.
            if (! $pricePreviewOnly && $effective['requires_payment'] && $priceMinor !== null && $priceMinor <= 0) {
                $priceMinor = null;
            }
            $inFuture = $start->greaterThanOrEqualTo(CarbonImmutable::now(config('app.timezone'))->addMinutes($leadTime));
            $selectable = $canSelect && ! $cellStale && (! $pricePreviewOnly || $refresh['state'] !== 'failed') && $inFuture && $start->lessThanOrEqualTo($latestStart)
                && ($status === 'available' || ($pricePreviewOnly && $status === 'unknown' && $inHours))
                && $priceMinor !== null;

            if ($venue->occupancy_requires_confirmation && $status === 'available') {
                // Not booked in MSKBA does not mean externally confirmed free.
                $status = 'requestable';
            }

            $inquiryWithinHours = $inquiryHours === null || $inquiryHours->contains(static fn ($row): bool =>
                $startTime >= substr((string) $row->starts_at, 0, 5)
                && $endTime <= VenueScheduleClock::end((string) $row->ends_at));
            $sourceBlocked = $sourceParts->contains(static fn ($row): bool =>
                in_array($row->status, ['booked', 'unavailable'], true));
            $manualClosed = $manualClosures->contains(static fn ($row): bool =>
                $row->start_minute < ($index + 1) * $step && $row->end_minute > $index * $step);
            // Separate capability: no successful quote or fresh full source
            // coverage is required to ask a question. Explicit blocked
            // intervals and read-only previews never advertise this action.
            $inquiryAllowed = ! $pricePreviewOnly && $rentalEnabled && $inFuture && $start->lessThanOrEqualTo($latestStart)
                && $inquiryWithinHours && ! $manualClosed && ! $isBusy && ! $sourceBlocked
                && in_array($status, ['unknown', 'requestable', 'available'], true)
                && ($status !== 'available' || $cellStale || $priceMinor === null || $refresh['state'] === 'failed');

            // Source tariffs remain untouched; public prices include the
            // effective commission and tariffs for one individual interval.
            // A multi-interval selection gets its own server-side preview:
            // fixed commissions must only be charged once per booking.
            $basePriceMinor = $priceMinor;
            $priceBreakdown = null;
            if ($basePriceMinor !== null) {
                $basePriceMinor = $effective['requires_payment'] ? (int) $basePriceMinor : 0;
                $adjusted = $campusDirect ? ['total_minor' => $basePriceMinor] : $this->pricingRules->evaluate(
                    $venue, $court, $start, $step, $step,
                    $scope, $basePriceMinor, $ruleContext ??= $this->pricingRules->prepare($venue, $court),
                );
                $priceBreakdown = $this->commissions->calculate(
                    $venue, $court, $adjusted['total_minor'], $policy?->currency ?? 'RUB',
                    $commissionContext ??= $this->commissions->prepare($venue, $court),
                );
                $priceMinor = $priceBreakdown['total_minor'];
            }

            $coveringBookings = $status === 'booked' ? $bookings->filter(
                static fn (VenueBooking $booking): bool => $booking->starts_at->lessThanOrEqualTo($start)
                    && $booking->ends_at->greaterThanOrEqualTo($end),
            ) : collect();
            $booking = $coveringBookings->count() === 1 ? $coveringBookings->first() : null;
            $event = $booking === null ? null
                : ($booking->event ?? $linkedEvents->get($booking->id));
            $isPublicEvent = $event !== null
                && $event->visibility === EventVisibilityEnum::PUBLIC
                && in_array($event->status, [
                    EventStatusEnum::PUBLISHED, EventStatusEnum::COMPLETED,
                    EventStatusEnum::CANCELLED,
                ], true);
            $eventDetails = null;
            if ($event !== null && ! isset($publicEventCache[$event->id])) {
                // Visibility-safe summary for *every* attached event. Private
                // events are visible as occupied activities but never disclose
                // title, description, participants, organizer or a route.
                $details = [
                    'public' => $isPublicEvent,
                    'visibility' => $isPublicEvent
                        ? 'Публичное'
                        : ($event->visibility === EventVisibilityEnum::PRIVATE
                            ? 'По приглашению' : 'Подробности не опубликованы'),
                    'type' => $event->type?->label() ?? 'Мероприятие',
                    'title' => $isPublicEvent ? $event->title : null,
                    'status' => $isPublicEvent ? $event->status?->label() : null,
                    'description' => null,
                    'url' => null,
                    'confirmed_count' => null,
                    'tentative_count' => null,
                    'max_participants' => null,
                    'organizer_name' => null,
                    'organizer_user_id' => null,
                    'participation' => null,
                    'discussion' => null,
                ];
                if ($isPublicEvent) {
                    if ($publicLocationCards === null && $venue->isPubliclyVisible() && $court->isPublished()) {
                        $address = $venue->location?->address?->full_address ?: $venue->raw_address;
                        $venuePhoto = $venue->representativePhoto();
                        $courtPhoto = $court->media->where('collection', 'gallery')->sortBy('sort_order')->first();
                        $publicLocationCards = [
                            'venue' => [
                                'name' => $venue->name, 'address' => $address,
                                'image_url' => $venuePhoto?->publicUrl(),
                                'url' => route('venues.show', $venue->routeIdentifier()),
                                'display_tags' => [],
                            ],
                            'court' => [
                                'name' => $court->publicName(), 'address' => $address,
                                'image_url' => $courtPhoto?->publicUrl(),
                                'url' => route('venues.courts.show', [$venue->routeIdentifier(), $court->routeIdentifier()]),
                                'display_tags' => array_values(array_filter([$court->surface_type?->label()])),
                            ],
                        ];
                    }
                    $organizer = $event->organizerActor?->user;
                    $organizerName = trim(implode(' ', array_filter([
                        $organizer?->profile?->first_name,
                        $organizer?->profile?->last_name,
                    ]))) ?: ($organizer?->username ?: 'Организатор');
                    $counts = $this->eventParticipation->publicStatusCounts($event);
                    $participant = $viewer === null ? null
                        : $this->eventParticipation->effectiveParticipant($event, $viewer);
                    $isOrganizer = $participant?->role === EventParticipantRoleEnum::ORGANIZER;
                    $wasConfirmed = $participant?->status === EventParticipantStatusEnum::CONFIRMED;
                    $alreadyAttending = $wasConfirmed
                        && $participant->confirmation_version === $event->participation_confirmation_version;
                    $hasPlaces = $event->max_participants === null
                        || $counts['confirmed'] < $event->max_participants;
                    $isOpen = $event->status === EventStatusEnum::PUBLISHED
                        && $event->ends_at->isFuture();
                    // Mirror the existing ShowVenueHandler / Event participation
                    // eligibility. Final validation always occurs in the use case.
                    $canJoin = $isOpen && ! $alreadyAttending && (
                        $isOrganizer ? (! $wasConfirmed && $hasPlaces)
                            : ($hasPlaces || $wasConfirmed)
                    );
                    $canTentative = $isOpen && ! $hasPlaces && ! $alreadyAttending
                        && ! $isOrganizer && ! $canJoin;
                    $joinState = match (true) {
                        ! $isOpen => 'ended',
                        $alreadyAttending => 'joined',
                        $isOrganizer && ! $canJoin => 'organizer',
                        $canJoin && $wasConfirmed => 'reconfirm',
                        $canJoin => 'open',
                        ! $hasPlaces => 'full',
                        default => 'unavailable',
                    };
                    $joinMethod = $isOrganizer && $canJoin ? 'POST' : 'PATCH';
                    $joinUrl = ($canJoin || $canTentative)
                        ? ($joinMethod === 'POST'
                            ? route('events.join', $event->routeIdentifier())
                            : route('events.participation', $event->routeIdentifier()))
                        : null;
                    $wall = app(\App\Modules\Social\Application\Services\SocialWallService::class);
                    $discussion = $isOpen && ($event->discussion_enabled ?? true) && $wall->canViewEvent($event, $viewer)
                        ? ['url' => route('events.show', $event->routeIdentifier()).'#event-discussion',
                            'can_post' => $wall->canCommentOnEvent($event, $viewer)]
                        : null;
                    $details = [
                        ...$details,
                        'discussion' => $discussion,
                        'location_cards' => $publicLocationCards === null || (int) $event->venue_id !== (int) $venue->id ? null : [
                            'venue' => $publicLocationCards['venue'],
                            'court' => (int) $event->venue_court_id === (int) $court->id ? $publicLocationCards['court'] : null,
                        ],
                        'description' => Str::limit(trim(strip_tags((string) $event->description)), 500),
                        'url' => route('events.show', $event->routeIdentifier()),
                        'confirmed_count' => $counts['confirmed'],
                        'tentative_count' => $counts['tentative'],
                        'max_participants' => $event->max_participants,
                        'organizer_name' => $organizerName,
                        'organizer_user_id' => $organizer?->id,
                        'participation' => [
                            'state' => $joinState,
                            'can_join' => $canJoin,
                            'can_tentative' => $canTentative,
                            'join_method' => $joinMethod,
                            'join_url' => $joinUrl,
                        ],
                    ];
                }
                $publicEventCache[$event->id] = $details;
            }
            if ($event !== null) {
                $eventDetails = $publicEventCache[$event->id];
            }

            // Never reveal ownership or a booking identifier to another user.
            // The existing event-from-booking handler enforces these rules again.
            $canCreateEvent = $booking !== null && $event === null
                && $viewer !== null
                && $booking->requester_user_id === $viewer->id
                && $booking->flow === 'rental'
                && $booking->status === VenueBookingStatusEnum::CONFIRMED
                && $booking->starts_at->isFuture()
                && $booking->event_id === null
                && config('features.venue_rental.booking_events', false);

            // The schedule is public; a request URL and the customer's login
            // must only be returned to a currently authorized participant.
            $bookingUrl = null;
            $requesterLogin = null;
            $requesterIsViewer = false;
            if ($booking !== null && $booking->public_id !== null && $booking->flow !== 'external'
                && $booking->status === VenueBookingStatusEnum::CONFIRMED
                && $viewer !== null && $viewerActor !== null) {
                $isRequester = in_array((int) $booking->requester_user_id, $viewerIdentityIds, true);
                $confirmedByUserId = $booking->transitions->last()?->actor?->user_id;
                $isConfirmingRepresentative = $confirmedByUserId !== null
                    && in_array((int) $confirmedByUserId, $viewerIdentityIds, true);
                if ($isRequester || $isSuperadmin || $isConfirmingRepresentative) {
                    try {
                        // Do not advertise a link that the booking controller
                        // would reject after a representative's rights change.
                        $this->bookingAuthorization->assertCanView($viewerActor, $booking, $venue);
                        $bookingUrl = route('account.venue-bookings.show', $booking);
                        $requesterLogin = $booking->requester?->canonical()->username;
                        $requesterIsViewer = $isRequester;
                    } catch (VenueBookingTransitionException) {
                        // Booking details stay private, even in a public timetable.
                    }
                }
            }

            // The public busy color is deliberately broader than eligibility
            // for a claim. Only a wholly occupied external fact is eligible;
            // MSKBA bookings (even a partial overlap) cannot be appropriated.
            $externalClaimAllowed = false;
            if (! $pricePreviewOnly && $rentalEnabled && $status === 'booked' && ! $cellStale && $start->isFuture()
                && ! in_array($refresh['state'], ['updating', 'failed', 'stale'], true)
                && $bookings->count() < 500
                && ! $bookings->contains(static fn (VenueBooking $entry): bool => $entry->starts_at->lt($end) && $entry->ends_at->gt($start))) {
                $manualFacts = ($occupancyDays[$date] ?? collect())->map(static fn ($row): array => [
                    'start' => (int) $row->start_minute,
                    'end' => (int) $row->end_minute,
                    'status' => (string) $row->status,
                    'fresh' => true, // Manual facts remain current until replaced by an operator.
                ]);
                $fromMinute = $index * $step;
                $toMinute = ($index + 1) * $step;
                $evidence = \App\Modules\VenueBooking\Application\Services\ExternalRentalClaimEvidence::class;
                if ($snapshot === null) {
                    $externalClaimAllowed = $evidence::covers($manualFacts, $fromMinute, $toMinute);
                } else {
                    $sourceFacts = $sourceParts->map(fn ($row): array => [
                        'start' => $row->starts_at->getTimestamp(),
                        'end' => $row->ends_at->getTimestamp(),
                        'status' => (string) $row->status,
                        'fresh' => (bool) $row->day_complete && ! $snapshot->slotIsStale($row),
                    ]);
                    $contradictory = $manualFacts->contains(static fn (array $fact): bool =>
                        $fact['start'] < $toMinute && $fact['end'] > $fromMinute && $fact['status'] !== 'booked');
                    $externalClaimAllowed = $scope === VenueBookingScopeEnum::WHOLE && ! $contradictory
                        && $evidence::covers($sourceFacts, $startTimestamp, $endTimestamp);
                }
            }

            $ownedRentalAllowed = $canAttachOwned && $booking !== null && $event === null && $booking->event_id === null
                && $booking->status === VenueBookingStatusEnum::CONFIRMED && $booking->starts_at->isFuture()
                && (int) $booking->venue_court_id === $court->id && $booking->scope === $scope
                && (($booking->flow === 'rental' && in_array((int) $booking->requester_user_id,$viewerIdentityIds,true) && $booking->eventIntent === null)
                    || ($booking->flow === 'external' && in_array((int) $booking->id,$ownedExternalIds,true)));
            $slots[] = [
                'owned_rental_allowed' => $ownedRentalAllowed,
                'external_claim_allowed' => $externalClaimAllowed,
                'booking_group' => $booking === null ? null : [
                    'key' => substr(hash_hmac('sha256', $date.'|'.$booking->id, (string) config('app.key')), 0, 24),
                    'has_event' => $event !== null,
                    'event' => $eventDetails,
                    'create_event_url' => $canCreateEvent
                        ? route('account.venue-bookings.event.create', $booking)
                        : null,
                    'request_url' => $bookingUrl,
                    'requester_login' => $requesterLogin,
                    'requester_is_viewer' => $requesterIsViewer,
                ],
                'starts_at' => $startTime,
                'ends_at' => $endTime,
                'status' => $status,
                'selectable' => $selectable,
                'future' => $start->greaterThanOrEqualTo(CarbonImmutable::now(config('app.timezone'))),
                'stale' => $cellStale,
                'observed_at' => $snapshot === null ? null : $sourceParts->map(fn ($row) => $snapshot->slotObservedAt($row)->utc()->toIso8601String())->min(),
                'inquiry_allowed' => $inquiryAllowed,
                'base_price_minor' => $basePriceMinor,
                'price_minor' => $priceMinor,
                'pricing_breakdown' => $priceBreakdown === null ? null : [
                    'portal_fee_minor' => $priceBreakdown['portal_fee_minor'],
                    'agent_fee_minor' => $priceBreakdown['agent_fee_minor'],
                ],
            ];
        }

        $preview = null;
        if ($previewStart !== null || $previewDurationMinutes !== null) {
            if ($previewStart === null || $previewDurationMinutes === null
                || ! preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]$/D', $previewStart)
                || $previewDurationMinutes < $step
                || $previewDurationMinutes > $maximum
                || $previewDurationMinutes % $step !== 0) {
                throw new InvalidArgumentException('Некорректный интервал для расчёта стоимости.');
            }
            $first = collect($slots)->search(
                static fn (array $slot): bool => $slot['starts_at'] === $previewStart,
            );
            $count = intdiv($previewDurationMinutes, $step);
            $selected = $first === false ? [] : array_slice($slots, $first, $count);
            if (count($selected) !== $count || collect($selected)->contains(
                static fn (array $slot): bool =>
                    ! $slot['selectable'] || ! in_array($slot['status'], $pricePreviewOnly ? ['available', 'requestable', 'unknown'] : ['available'], true)
                    || $slot['base_price_minor'] === null,
            )) {
                throw new InvalidArgumentException('Выбранные интервалы недоступны для расчёта.');
            }

            $baseAmount = array_sum(array_column($selected, 'base_price_minor'));
            $priceAfterRules = $campusDirect ? ['total_minor' => $baseAmount] : $this->pricingRules->evaluate(
                $venue, $court, $day->setTimeFromTimeString($previewStart),
                $previewDurationMinutes, $step, $scope, $baseAmount,
            );
            $breakdown = $this->commissions->calculate(
                $venue, $court, $priceAfterRules['total_minor'], $policy?->currency ?? 'RUB',
            );
            $preview = [
                'base_amount_minor' => $baseAmount,
                'after_rules_minor' => $priceAfterRules['total_minor'],
                'provider_amount_minor' => $breakdown['provider_amount_minor'],
                'portal_fee_minor' => $breakdown['portal_fee_minor'],
                'agent_fee_minor' => $breakdown['agent_fee_minor'],
                'total_minor' => $breakdown['total_minor'],
            ];
        }

        // A display cache must not extend an imported observation's freshness.
        $displayCacheSeconds = FindSportOnDemandRefresh::REFRESH_AFTER_SECONDS;
        if ($snapshot !== null) {
            $ttl = min($displayCacheSeconds, $snapshot->freshness_ttl_seconds);
            $oldest = $sourceSlots->isEmpty() ? $snapshot->observed_at->getTimestamp()
                : $sourceSlots->map(fn ($row) => $snapshot->slotObservedAt($row)->getTimestamp())->min();
            $displayCacheSeconds = max(0, min($ttl, $oldest + $ttl - now()->getTimestamp()));
        }
        if (in_array($refresh['state'], ['updating', 'failed', 'stale'], true)) {
            $displayCacheSeconds = min($displayCacheSeconds, 15);
        }

        return [
            'viewer_authenticated' => $viewer !== null,
            'price_preview' => $preview,
            'date' => $date,
            'venue_court_id' => $court->id,
            'scope' => $scope->value,
            'venue_court_name' => $court->publicName(),
            'timezone' => config('app.timezone'),
            'step_minutes' => $step,
            'minimum_minutes' => $minimum,
            'maximum_minutes' => $maximum,
            'booking_enabled' => $rentalEnabled,
            'price_preview_enabled' => $pricePreviewEnabled,
            'occupancy_requires_confirmation' => (bool) $venue->occupancy_requires_confirmation,
            'occupancy_evidence_required' => $evidenceRequired,
            'last_updated_at' => $snapshot?->observed_at?->setTimezone(config('app.timezone'))->format('d.m.Y H:i:s'),
            'refresh_interval_seconds' => FindSportOnDemandRefresh::REFRESH_AFTER_SECONDS,
            'display_cache_seconds' => $displayCacheSeconds,
            'refresh_state' => $refresh['state'],
            'refresh_message' => $refresh['message'],
            'stale' => $stale,
            'freshness_mode' => $snapshot?->parser_version === \App\Modules\VenueIntegration\Application\Services\ScopedFindSportReconciliation::PARSER ? 'interval' : 'snapshot',
            'slots' => $slots,
        ];
    }
}
