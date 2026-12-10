@php
    $rentalCourts = $venue->courts()->published()->get();
    $calendarCourt = $rentalCourts->firstWhere('id', $court?->id) ?? $rentalCourts->first();
    $originalStart = $event->starts_at?->setTimezone($timezone);
    $rentalSchedule = app(\App\Modules\Venue\Application\Services\PublicVenueDaySchedule::class);
    $eventRentalCourts = $rentalCourts->map(fn ($option) => [
        'id' => $option->id, 'name' => $option->publicName(),
        'calendarMaxDate' => $rentalSchedule->maximumDisplayDate($venue, $option, $policy)->toDateString(),
    ])->values();
    $calendarMaxDatePayload = (object) $eventRentalCourts->pluck('calendarMaxDate', 'id')->all();
@endphp
<dialog class="app-venue-overlay app-venue-day-dialog" data-venue-day-dialog data-event-rental-calendar
    data-venue-name="{{ $venue->name }}"
    data-event-rental-courts='@json($eventRentalCourts, JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_HEX_TAG)'
    data-calendar-max-dates='@json($calendarMaxDatePayload, JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_HEX_TAG)'
    data-original-date="{{ $originalStart?->toDateString() }}"
    data-original-time="{{ $originalStart?->format('H:i') }}"
    data-original-end="{{ $event->ends_at?->setTimezone($timezone)->format('Y-m-d\TH:i') }}"
    data-original-court="{{ $event->venue_court_id }}"
    data-original-scope="{{ $event->planned_booking_scope?->value ?? 'whole' }}"
    data-retry-message="{{ session('event_rental_error') }}"
    data-studio-timezone="{{ config('app.timezone') }}"
    data-day-url="{{ route('venues.schedule.day', $venue->id) }}"
    data-court-id="{{ $calendarCourt?->id }}" data-court-name="{{ $calendarCourt?->publicName() }}"
    data-event-calendar-court="{{ $calendarCourt?->id }}" data-event-free="{{ !$policy && $venue->hasFreeAccess() ? '1' : '0' }}"
    aria-labelledby="app-venue-day-dialog-title">
    <div class="app-venue-overlay__header">
        <h2 id="app-venue-day-dialog-title" data-venue-day-title>Выбор времени аренды</h2>
        <button type="button" class="icon-button" data-venue-overlay-close aria-label="Закрыть"><svg aria-hidden="true" viewBox="0 0 24 24"><path d="M5 5L19 19M19 5L5 19"/></svg></button>
    </div>
    @include('theme::pages.venues.partials.day-calendar', ['court' => $calendarCourt])
    <label data-venue-extra-date-label hidden>Перейти к дате <input type="date" data-venue-extra-date></label>
    <p class="app-venue-day-dialog__status" role="status" aria-live="polite" data-venue-day-status hidden></p>
    <div class="app-venue-day-dialog__grid" data-venue-day-slots data-schedule-studio="1" aria-label="Интервалы бронирования"></div>
    <form method="POST" action="{{ route('events.booking.quote', $event->routeIdentifier()) }}" class="app-venue-day-dialog__footer" data-venue-day-booking-form
        @if($owner && $rentalFeatures && app(\App\Modules\VenueBooking\Application\Services\VenueExternalRentalClaims::class)->available())
            data-external-claim-viewer="1"
            data-external-claim-url="{{ route('events.booking.external-claim', $event->routeIdentifier()) }}"
            data-external-claim-event="1"
            data-external-claim-channels='@json(\App\Modules\VenueBooking\Application\Services\VenueExternalRentalClaims::CHANNEL_LABELS, JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_HEX_TAG)'
        @endif>
        @csrf
        <input type="hidden" name="expected_version" value="{{ $event->participation_confirmation_version }}">
        <input type="hidden" name="rental_action" value="select">
        <input type="hidden" name="venue_court_id" data-venue-day-court>
        <input type="hidden" name="starts_at" data-venue-day-start>
        <input type="hidden" name="duration_minutes" data-venue-day-duration>
        <input type="hidden" name="scope" value="whole">
        <div class="app-venue-day-dialog__selection">
            <strong data-venue-day-summary>Выберите время</strong>
            <span data-venue-day-minimum></span>
            <span>Весь зал</span>
        </div>
        <button type="submit" class="button primary" data-venue-day-book disabled>Выбрать это время</button>
    </form>
</dialog>
@include('theme::pages.venues.partials.day-event-dialog')
