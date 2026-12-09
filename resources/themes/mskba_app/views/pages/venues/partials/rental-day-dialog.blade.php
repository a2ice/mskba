@php
    $rentalPricePreview = $rentalPricePreview ?? false;
    $calendarMaxDatePayload = (object) collect($venue->courtSchedules)->pluck('calendarMaxDate', 'id')->all();
    $dayDialogTitleId = $rentalPricePreview ? 'event-price-day-dialog-title' : 'app-venue-day-dialog-title';
@endphp
<dialog class="app-venue-overlay app-venue-day-dialog" data-venue-day-dialog @if($rentalPricePreview) data-event-rental-price-preview @endif
    data-venue-name="{{ $rentalPricePreview ? '' : $venue->name }}"
    data-studio-timezone="{{ config('app.timezone') }}"
    data-day-url="{{ route('venues.schedule.day', $venue->id) }}"
    data-calendar-max-dates='@json($calendarMaxDatePayload, JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_HEX_TAG)'
    data-court-id="{{ count($rentalSearchCourts) === 1 ? $rentalSearchCourts[0]['id'] : '' }}"
    data-court-name="{{ count($rentalSearchCourts) === 1 ? $rentalSearchCourts[0]['name'] : '' }}"
    aria-labelledby="{{ $dayDialogTitleId }}">
    <div class="app-venue-overlay__header">
        <h2 id="{{ $dayDialogTitleId }}" data-venue-day-title>{{ $venue->name }}</h2>
        <button type="button" class="icon-button" data-venue-overlay-close aria-label="Закрыть">
            <svg aria-hidden="true" viewBox="0 0 24 24"><path d="M18 6l-12 12"/><path d="M6 6l12 12"/></svg>
        </button>
    </div>
    <div data-rental-result-header hidden>
        <div class="mskba-wizard__progress"><progress value="2" max="2" aria-label="Прогресс мастера"></progress><span>ШАГ 2 / 2</span></div>
        <p class="app-rental-search__note" data-rental-result-note role="status"></p>
        <div class="app-rental-search__tabs mskba-scroll" data-rental-result-courts role="group" aria-label="Залы"></div>
    </div>
    @include($rentalPricePreview ? 'rental-preview::day-calendar' : 'theme::pages.venues.partials.day-calendar')
    <label data-venue-extra-date-label hidden>Перейти к дате <input type="date" data-venue-extra-date></label>
    <p class="app-venue-day-dialog__status" role="status" aria-live="polite"
        data-venue-day-status hidden></p>
    <div class="app-venue-day-dialog__grid mskba-scroll" data-venue-day-slots data-schedule-studio="1" aria-label="{{ $rentalPricePreview ? 'Интервалы для расчёта стоимости' : 'Интервалы бронирования' }}"></div>
    @if($rentalPricePreview)
        <form method="dialog" class="app-venue-day-dialog__footer" data-venue-day-booking-form>
    @else
        <form method="POST" action="{{ route('venues.rental.quote', $venue->id) }}"
            class="app-venue-day-dialog__footer" data-venue-day-booking-form
            @if(config('features.venue_rental.rental_flow') && config('features.venue_rental.private_conversations') && config('features.venue_rental.conversations'))
                data-external-claim-viewer="{{ auth()->check() ? '1' : '0' }}"
                data-external-claim-url="{{ route('venues.external-rental-claims.store', $venue->id) }}"
                data-external-claim-channels='@json(\App\Modules\VenueBooking\Application\Services\VenueExternalRentalClaims::CHANNEL_LABELS, JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_HEX_TAG)'
            @endif
            data-pre-request-url="{{ route('venues.pre-requests.store', $venue->id) }}"
            data-pre-request-prepare-url="{{ route('venues.pre-requests.prepare', $venue->id) }}"
            data-pre-request-stage-url="{{ route('venues.pre-requests.stage', $venue->id) }}">
        @csrf
        <input type="hidden" name="idempotency_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
    @endif
        <input type="hidden" name="venue_court_id" data-venue-day-court>
        <input type="hidden" name="starts_at" data-venue-day-start>
        <input type="hidden" name="duration_minutes" data-venue-day-duration>
        <input type="hidden" name="scope" value="whole">
        <div class="app-venue-day-dialog__selection">
            <strong data-venue-day-summary>Выберите время</strong>
            <span data-venue-day-minimum></span>
        </div>
        <button type="button" class="button secondary" data-rental-result-back hidden>Назад</button>
        <button type="submit" class="button primary" data-venue-day-book disabled>
            {{ $rentalPricePreview ? 'Применить цену и время' : 'Забронировать' }}
        </button>
    </form>
    @unless($rentalPricePreview)
        @include('partials.venues.schedule-inquiry-drawer')
    @endunless
</dialog>
