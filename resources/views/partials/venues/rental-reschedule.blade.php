@if($isRequester && config('features.venue_rental.booking_events')
    && $booking->status === \App\Modules\Event\Domain\Enums\VenueBookingStatusEnum::CONFIRMED
    && $booking->starts_at->isFuture() && $booking->event)
    <p class="muted">Для переноса подтверждённой аренды необходимо согласовать новое время и условия расчёта с площадкой. Прямое изменение брони недоступно.</p>
@endif
