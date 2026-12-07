@if($isRequester && config('features.venue_rental.booking_events')
    && $booking->status === \App\Modules\Event\Domain\Enums\VenueBookingStatusEnum::CONFIRMED
    && $booking->starts_at->isFuture() && $booking->event)
    @php
        $moveActor = app(\App\Modules\Identity\Application\Services\CurrentActorResolver::class)->resolveForRequest(request());
        $moveAllowed = $moveActor !== null && app(\App\Modules\VenueBooking\Application\Services\CalendarRentalReschedule::class)
            ->allows($booking, $booking->event, $moveActor);
        $moveTimezone = $booking->venue->schedule?->timezone ?: config('app.timezone', 'Europe/Moscow');
        $moveDuration = (int) $booking->starts_at->diffInMinutes($booking->ends_at);
    @endphp
    @if($moveAllowed)
        <details class="app-rental-inbox__decision">
            <summary class="button secondary btn btn--secondary">Перенести время</summary>
            <form method="POST" action="{{ route('account.venue-bookings.event.reschedule', [$booking, $booking->event]) }}"
                class="app-rental-inbox__fields" data-rental-reschedule>
                @csrf
                <input type="hidden" name="version" value="{{ $booking->optimistic_version }}">
                <input type="hidden" name="venue_id" value="{{ $booking->venue_id }}">
                <input type="hidden" name="venue_court_id" value="{{ $booking->venue_court_id }}">
                <input type="hidden" name="scope" value="{{ $booking->scope->value }}">
                <input type="hidden" name="duration_minutes" value="{{ $moveDuration }}">
                <p>Зал и продолжительность ({{ $moveDuration }} мин) сохраняются. Старая бронь действует до успешного переноса.</p>
                <label>Новое начало ({{ $moveTimezone }})
                    <input type="datetime-local" class="form-control" name="starts_at" value="{{ old('starts_at') }}" required>
                </label>
                @if($moveTimezone === 'Europe/Moscow')
                    <button class="button secondary btn btn--secondary" type="button" data-reschedule-open hidden>Выбрать в расписании</button>
                    <div data-reschedule-calendar hidden
                        data-day-url="{{ route('venues.schedule.day', $booking->venue_id) }}"
                        data-timezone="{{ $moveTimezone }}"
                        data-from="{{ \Carbon\CarbonImmutable::now('Europe/Moscow')->toDateString() }}"
                        data-to="{{ \Carbon\CarbonImmutable::now('Europe/Moscow')->addDays(8)->toDateString() }}">
                        <label>Дата
                            <input type="date" data-quote-calendar-date disabled
                                min="{{ \Carbon\CarbonImmutable::now('Europe/Moscow')->toDateString() }}"
                                max="{{ \Carbon\CarbonImmutable::now('Europe/Moscow')->addDays(8)->toDateString() }}">
                        </label>
                        <div data-quote-calendar-host></div>
                        <p data-quote-calendar-status role="status" aria-live="polite"></p>
                        <button class="button secondary btn btn--secondary" type="button" data-quote-calendar-retry hidden>Повторить загрузку</button>
                        <button class="button primary btn btn--primary" type="button" data-quote-calendar-apply disabled>Применить выбранное время</button>
                    </div>
                @endif
                <p data-reschedule-note role="status" hidden></p>
                <label><input type="checkbox" name="confirmed" value="1" required> Подтверждаю перенос брони и связанного мероприятия.</label>
                <button class="button primary btn btn--primary" type="submit">Подтвердить перенос</button>
            </form>
        </details>
    @else
        <p class="muted">Для изменения условий этой аренды требуется отдельное согласование с площадкой. Используйте переписку по заявке.</p>
    @endif
@endif
