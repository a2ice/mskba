<?php

namespace App\Modules\VenueBooking\Application\UseCases;

use App\Modules\Event\Application\Services\EventVenueInterestService;
use App\Modules\Event\Domain\Enums\EventStatusEnum;
use App\Modules\Event\Domain\Enums\VenueBookingStatusEnum;
use App\Modules\Event\Domain\Events\EventChanged;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Identity\Application\Services\VerifiedContactOperationalPermissionGranter;
use App\Modules\Identity\Domain\Models\Actor;
use App\Modules\Venue\Domain\Models\Venue;
use App\Modules\VenueBooking\Domain\Models\VenueBooking;
use App\Support\Features\FeatureFlags;
use App\Support\Features\VenueRentalFeature;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Link existing aggregates without making a new booking, transitioning payment
 * or booking status, changing event time, or publishing the event.
 */
final readonly class AttachExistingVenueBookingToEventHandler
{
    public function __construct(
        private FeatureFlags $features,
        private VerifiedContactOperationalPermissionGranter $contacts,
        private EventVenueInterestService $interests,
    ) {}

    public function handle(int $bookingId, int $eventId, Actor $actor): Event
    {
        $this->features->ensureEnabled(VenueRentalFeature::BOOKING_EVENTS);
        $user = $actor->user?->canonical();
        abort_unless($user !== null && ! $user->isBlocked() && ! $user->trashed()
            && $this->contacts->hasVerifiedContact($user), 403);

        $reference = VenueBooking::query()->findOrFail($bookingId);

        return DB::transaction(function () use ($reference, $bookingId, $eventId, $user): Event {
            // Match EventVenueBookingController: venue -> event -> booking.
            Venue::query()->lockForUpdate()->findOrFail($reference->venue_id);
            $event = Event::query()->lockForUpdate()->findOrFail($eventId);
            $booking = VenueBooking::query()->lockForUpdate()->findOrFail($bookingId);

            // Both sides must belong to the same canonical account.
            abort_unless($event->organizerActor?->user?->canonical()->id === $user->id
                && $booking->requester?->canonical()->id === $user->id, 404);

            if ((int) $event->booking_id === $bookingId && (int) $booking->event_id === $eventId) {
                return $event;
            }

            if ($booking->venue_id !== $reference->venue_id
                || $event->booking_id !== null || $booking->event_id !== null
                || $event->booking()->exists()
                || Event::withTrashed()->where('booking_id', $bookingId)->exists()) {
                $this->reject('Мероприятие или бронирование уже связано с другой записью. Обновите страницу.');
            }

            if ($booking->flow !== 'rental'
                || ! in_array($booking->status, [VenueBookingStatusEnum::REQUESTED, VenueBookingStatusEnum::HELD, VenueBookingStatusEnum::CONFIRMED], true)
                || ! $booking->starts_at->isFuture()
                || ! in_array($event->status, [EventStatusEnum::DRAFT, EventStatusEnum::PUBLISHED], true)) {
                $this->reject('Привязать можно только действующую будущую аренду к черновику или опубликованному мероприятию.');
            }

            // An explicit schedule correction must happen separately. Never
            // silently move an event or overwrite its participant pricing.
            if ((int) $event->venue_id !== (int) $booking->venue_id
                || $event->venue_court_id !== $booking->venue_court_id
                || $event->starts_at === null || ! $event->starts_at->equalTo($booking->starts_at)
                || $event->ends_at === null || ! $event->ends_at->equalTo($booking->ends_at)
                || ($event->planned_booking_scope !== null && $event->planned_booking_scope !== $booking->scope)) {
                $this->reject('Площадка, зал, время или область аренды не совпадают. Сначала согласуйте параметры мероприятия.');
            }

            $event->forceFill([
                'booking_id' => $booking->id,
                'booking_deferred' => true,
                'booking_snapshot' => [
                    'booking_public_id' => $booking->public_id,
                    'venue_court_id' => $booking->venue_court_id,
                    'venue_court_name' => data_get($booking->quote_snapshot, 'request.venue_court_name'),
                    'venue_court_alias' => data_get($booking->quote_snapshot, 'request.venue_court_alias'),
                    'scope' => $booking->scope?->value,
                    'starts_at' => $booking->starts_at->toIso8601String(),
                    'ends_at' => $booking->ends_at->toIso8601String(),
                    'pricing' => data_get($booking->quote_snapshot, 'pricing'),
                    'policy_version' => data_get($booking->quote_snapshot, 'policy.version'),
                ],
            ])->save();
            $booking->forceFill(['event_id' => $event->id])->save();
            // Close only an already existing demand signal; do not create one.
            $this->interests->markBookingRequested($event);
            DB::afterCommit(static fn () => event(new EventChanged($event->id)));

            return $event;
        }, 3);
    }

    private function reject(string $message): never
    {
        throw ValidationException::withMessages(['booking' => $message]);
    }
}
