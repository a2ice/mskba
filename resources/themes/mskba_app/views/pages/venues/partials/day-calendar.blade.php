@php
    $dayCalendarDates = collect(range(0, 8))->map(
        fn (int $offset) => \Carbon\CarbonImmutable::now(config('app.timezone'))->startOfDay()->addDays($offset)
    );
    $dayCalendarInfo = [];
    if (isset($scheduledDays) && $scheduledDays->isNotEmpty()) {
        foreach ($scheduledDays as $listed) {
            $dayCalendarInfo[$listed['date']] = [
                'hours' => collect($listed['intervals'] ?? [])->map(
                    fn ($hours) => $hours['startsAt'].'–'.(in_array($hours['endsAt'], ['23:59', '24:00'], true) ? '00:00' : $hours['endsAt'])
                )->implode(', '),
                'occupancy' => $listed['occupancyPercent'] ?? null,
                'occupancyKind' => $listed['occupancyKind'] ?? 'booked',
                'requestOnly' => $listed['occupancyRequiresConfirmation'] ?? false,
            ];
        }
    } else {
        // The quote screen has a real Venue model rather than the public
        // venue DTO. Resolve exactly the same effective hours/occupancy here.
        $calendarVenue = $venue instanceof \App\Modules\Venue\Domain\Models\Venue
            ? $venue : \App\Modules\Venue\Domain\Models\Venue::query()->findOrFail($venue->id);
        // Public venue DTOs expose courts as arrays, while quote pages pass
        // Eloquent models. Resolve a real court model before querying hours.
        $calendarCourt = isset($court) && $court instanceof \App\Modules\Venue\Domain\Models\VenueCourt
            ? $court : null;
        $selectedCourtId = $calendarCourt?->id
            ?? data_get($court ?? null, 'id')
            ?? data_get($venue->selectedCourt ?? null, 'id');
        if ($calendarCourt === null && $selectedCourtId) {
            $calendarCourt = $calendarVenue->courts()->find((int) $selectedCourtId);
        }
        $calendarCourt ??= $calendarVenue->primaryCourt()->first() ?? $calendarVenue->courts()->first();
        $effectiveHours = app(\App\Modules\Venue\Application\Services\EffectiveVenueHours::class);
        $occupationRows = [];
        foreach ($dayCalendarDates as $optionDate) {
            $intervals = $calendarCourt
                ? $effectiveHours->intervals($calendarVenue, $calendarCourt, $optionDate) : collect();
            $timeRanges = ($intervals ?? collect())->map(fn ($hours): array => [
                'startsAt' => substr((string) $hours->starts_at, 0, 5),
                'endsAt' => substr((string) $hours->ends_at, 0, 5),
            ])->values()->all();
            $occupationRows[] = ['date' => $optionDate->toDateString(), 'intervals' => $timeRanges];
            $dayCalendarInfo[$optionDate->toDateString()] = [
                'hours' => collect($timeRanges)->map(
                    fn ($hours) => $hours['startsAt'].'–'.(in_array($hours['endsAt'], ['23:59', '24:00'], true) ? '00:00' : $hours['endsAt'])
                )->implode(', '),
                'occupancy' => null,
                'requestOnly' => (bool) $calendarVenue->occupancy_requires_confirmation,
            ];
        }
        $occupation = app(\App\Modules\Venue\Application\Services\VenueScheduleDayOccupancy::class)
            ->summaryForDays($calendarVenue, $calendarCourt, $occupationRows, config('app.timezone'));
        foreach ($occupation['percentages'] as $date => $percentage) {
            $dayCalendarInfo[$date]['occupancy'] = $percentage;
            $dayCalendarInfo[$date]['occupancyKind'] = $occupation['kind'];
        }
    }
@endphp
<div class="app-venue-day-dialog__calendar" aria-label="Выбор даты">
    <button type="button" class="app-venue-day-dialog__nav" data-venue-day-nav="-1"
        aria-label="Предыдущий день" disabled>
        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m15 18-6-6 6-6"/></svg>
    </button>
    <div class="app-venue-day-dialog__dates mskba-scroll" data-venue-day-dates role="group" aria-label="Доступные даты">
        @foreach($dayCalendarDates as $dayOption)
            @php
                $dayDetail = $dayCalendarInfo[$dayOption->toDateString()] ?? ['hours' => '', 'occupancy' => null];
                $dayOccupancy = $dayDetail['occupancy'];
                $requestOnly = $dayDetail['requestOnly'] ?? false;
                $occupancyLabel = ($dayDetail['occupancyKind'] ?? 'booked') === 'unavailable'
                    ? ($dayOccupancy === null ? 'Нет данных о доступности' : 'Недоступно '.$dayOccupancy.'% интервалов с известным тарифом'.($requestOnly ? ' (остальная занятость уточняется)' : ''))
                    : ($requestOnly ? ($dayOccupancy === null ? 'Занятость уточняется' : 'Занято '.$dayOccupancy.'% (остальная занятость уточняется)') : ($dayOccupancy === null ? 'Нет данных о занятости' : 'Занято '.$dayOccupancy.'%'));
            @endphp
            <div class="app-venue-day-dialog__date-item" data-day-date="{{ $dayOption->toDateString() }}">
                <button type="button" class="app-venue-day-dialog__date app-venue-schedule__day app-venue-schedule__day--interactive"
                    data-venue-day-date="{{ $dayOption->toDateString() }}"
                    aria-pressed="false" aria-label="{{ $dayOption->locale('ru')->translatedFormat('j F, l') }}">
                    <strong @class(['app-venue-schedule__date', 'is-weekend' => $dayOption->isWeekend()])>{{ $dayOption->locale('ru')->translatedFormat('j M') }}</strong>
                    <span class="app-venue-day-dialog__date-hours">{{ $dayDetail['hours'] ?: 'Не работает' }}</span>
                </button>
                <div @class(['app-venue-schedule__occupancy', 'is-unknown' => $dayOccupancy === null, 'is-request-only' => $requestOnly])
                    data-day-occupancy
                    role="img"
                    aria-label="{{ $occupancyLabel }}">
                    <span class="app-venue-schedule__occupancy-booked" data-day-occupancy-booked
                        style="width:{{ $dayOccupancy ?? 0 }}%"></span>
                </div>
            </div>
        @endforeach
    </div>
    <button type="button" class="app-venue-day-dialog__nav" data-venue-day-nav="1"
        aria-label="Следующий день">
        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m9 18 6-6-6-6"/></svg>
    </button>
</div>
