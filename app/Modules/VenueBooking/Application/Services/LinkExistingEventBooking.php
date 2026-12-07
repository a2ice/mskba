<?php

namespace App\Modules\VenueBooking\Application\Services;

use App\Modules\Event\Application\Services\EventVenueInterestService;
use App\Modules\Event\Domain\Enums\EventStatusEnum;
use App\Modules\Event\Domain\Enums\VenueBookingStatusEnum;
use App\Modules\Event\Domain\Events\EventChanged;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Venue\Domain\Models\Venue;
use App\Modules\VenueBooking\Domain\Models\VenueBooking;
use App\Modules\VenueBooking\Domain\Models\VenueExternalRentalRecord;
use App\Modules\Event\Domain\Enums\VenueBookingScopeEnum;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class LinkExistingEventBooking
{
    public function events(User $user): Builder
    {
        return Event::query()->whereHas('organizerActor', fn ($query) => $query->whereIn('user_id', $user->canonical()->identityIds()))
            ->whereIn('status', [EventStatusEnum::DRAFT->value, EventStatusEnum::PUBLISHED->value])
            ->where(fn ($query) => $query->whereNull('starts_at')->orWhere('starts_at', '>', now()));
    }

    public function bookings(User $user): Builder
    {
        return VenueBooking::query()->whereIn('requester_user_id', $user->canonical()->identityIds())
            ->where('flow', 'rental')->where('starts_at', '>', now())
            ->whereIn('status', [VenueBookingStatusEnum::REQUESTED->value, VenueBookingStatusEnum::HELD->value, VenueBookingStatusEnum::CONFIRMED->value])
            ->whereDoesntHave('eventIntent');
    }

    // External records are offered only from the organizer's own event, never
    // through the customer booking inbox or ordinary rental command routes.
    public function bookingsForEvent(User $user, Event $event): Builder
    {
        $user = $user->canonical();
        $ordinary = $this->bookings($user)->select('id');
        $external = VenueBooking::query()->where('flow', VenueExternalRentalRecords::FLOW)
            ->where('status', VenueBookingStatusEnum::CONFIRMED->value)->where('starts_at', '>', now())
            ->whereNull('public_id')->whereNull('requester_user_id')
            ->whereIn('id', VenueExternalRentalRecord::query()->where('renter_kind', 'user')
                ->whereIn('renter_user_id', $user->identityIds())->select('venue_booking_id'))
            ->where('venue_id', $event->venue_id)->where('venue_court_id', $event->venue_court_id)
            ->where('starts_at', $event->starts_at)->where('ends_at', $event->ends_at)
            ->where('scope', ($event->planned_booking_scope ?? VenueBookingScopeEnum::WHOLE)->value);
        if (! $user->isConfirmed() || $user->isBlocked() || $user->trashed() || $user->isAnonymized()
            || $event->venue_court_id === null || $event->starts_at === null || $event->ends_at === null
            || ! $event->organizerActor()->whereIn('user_id', $user->identityIds())->exists()) {
            $external->whereRaw('1 = 0');
        }

        return VenueBooking::query()->where(fn ($query) => $query
            ->whereIn('id', $ordinary)->orWhereIn('id', $external->select('id')));
    }

    /** Unlink only a future external agreement; the rental remains confirmed. */
    public function detachExternal(User $user, \App\Modules\Identity\Domain\Models\Actor $actor, int $eventId, int $bookingId, int $version): Event
    {
        $user = $user->canonical();
        abort_unless($user->isConfirmed() && ! $user->isBlocked() && ! $user->trashed() && ! $user->isAnonymized()
            && $actor->user?->canonical()->id === $user->id, 403);
        $reference = VenueBooking::query()->where('flow', VenueExternalRentalRecords::FLOW)->findOrFail($bookingId);

        return DB::transaction(function () use ($user, $actor, $eventId, $bookingId, $version, $reference): Event {
            Venue::query()->whereKey($reference->venue_id)->lockForUpdate()->firstOrFail();
            $event = Event::query()->whereHas('organizerActor', fn ($query) => $query->whereIn('user_id', $user->identityIds()))
                ->lockForUpdate()->findOrFail($eventId);
            $booking = VenueBooking::query()->where('flow', VenueExternalRentalRecords::FLOW)->lockForUpdate()->findOrFail($bookingId);
            $record = VenueExternalRentalRecord::query()->where('venue_booking_id', $booking->id)->lockForUpdate()->firstOrFail();
            abort_unless(($record->renter_kind === 'user' && in_array((int) $record->renter_user_id, $user->identityIds(), true))
                || (int) data_get($event->booking_snapshot, 'external_link_invitation_id') > 0, 404);
            abort_unless($booking->venue_id === $reference->venue_id && $booking->optimistic_version === $version
                && (int) $event->booking_id === $bookingId && (int) $booking->event_id === $eventId
                && (bool) data_get($event->booking_snapshot, 'external_record')
                && (bool) data_get($event->booking_snapshot, 'independent_link'), 409, 'Связь изменилась. Обновите страницу.');
            abort_unless($booking->status === VenueBookingStatusEnum::CONFIRMED && $booking->starts_at->isFuture()
                && in_array($event->status, [EventStatusEnum::DRAFT, EventStatusEnum::PUBLISHED, EventStatusEnum::CANCELLED], true)
                && ! $event->trainingSession()->exists(), 409, 'Эту связь уже нельзя изменить.');

            // Same independent-event release path as ordinary rental cancellation,
            // without transitioning the rental or creating any new interest.
            app(EventVenueInterestService::class)->releaseLinkedBooking($booking);
            $booking->forceFill(['optimistic_version' => $version + 1])->save();
            \App\Modules\Audit\Domain\Models\AuditLog::query()->create([
                'actor_id' => $actor->id, 'auditable_type' => VenueBooking::class, 'auditable_id' => $booking->id,
                'event' => 'external_rental_event_detached', 'old_values' => ['event_id' => $eventId, 'version' => $version],
                'new_values' => ['event_id' => null, 'version' => $version + 1], 'metadata' => ['venue_id' => $booking->venue_id],
            ]);

            return $event->fresh();
        }, 3);
    }

    public function matches(Event $event, VenueBooking $booking): bool
    {
        return (int) $event->venue_id === (int) $booking->venue_id
            && ((int) $event->venue_court_id === (int) $booking->venue_court_id
                || ($booking->venue_court_id === null && $booking->scope === \App\Modules\Event\Domain\Enums\VenueBookingScopeEnum::WHOLE))
            && $event->starts_at?->equalTo($booking->starts_at)
            && $event->ends_at?->equalTo($booking->ends_at);
    }

    /** Both parties consented. Caller holds the venue, event, booking and metadata locks. */
    public function attachConsentedExternal(Event $event, VenueBooking $booking, int $invitationId): Event
    {
        abort_unless(DB::transactionLevel() > 0, 409);
        abort_unless($booking->flow === VenueExternalRentalRecords::FLOW
            && $booking->status === VenueBookingStatusEnum::CONFIRMED && $booking->starts_at->isFuture()
            && $booking->venue_court_id !== null && $booking->public_id === null && $booking->requester_user_id === null
            && $booking->event_id === null && $event->booking_id === null && ! $event->booking()->exists()
            && ! Event::withTrashed()->where('booking_id', $booking->id)->exists()
            && in_array($event->status, [EventStatusEnum::DRAFT, EventStatusEnum::PUBLISHED], true)
            && ! $event->trainingSession()->exists() && $this->matches($event, $booking)
            && ($event->planned_booking_scope ?? VenueBookingScopeEnum::WHOLE) === $booking->scope,
            409, 'Параметры мероприятия или аренды изменились.');
        return $this->persistLink($event, $booking, true, $invitationId);
    }

    private function persistLink(Event $event, VenueBooking $booking, bool $external, ?int $invitationId = null): Event
    {
        $event->forceFill([
            'booking_id' => $booking->id,
            'booking_deferred' => true,
            'planned_booking_scope' => $booking->scope,
            'booking_snapshot' => [
                'booking_public_id' => $booking->public_id,
                'venue_court_id' => $booking->venue_court_id,
                'scope' => $booking->scope?->value,
                'starts_at' => $booking->starts_at->toIso8601String(),
                'ends_at' => $booking->ends_at->toIso8601String(),
                'pricing' => data_get($booking->quote_snapshot, 'pricing'),
                'policy_version' => data_get($booking->quote_snapshot, 'policy.version'),
                'independent_link' => true,
                ...($external ? ['external_record' => true] : []),
                ...($invitationId !== null ? ['external_link_invitation_id' => $invitationId] : []),
            ],
        ])->save();
        $booking->forceFill(['event_id' => $event->id, 'event_time_sync_version' => null,
            ...($external ? ['optimistic_version' => $booking->optimistic_version + 1] : []),
        ])->save();
        app(EventVenueInterestService::class)->withdraw($event);
        if (! $event->isPreparationDraft()) {
            DB::afterCommit(static fn () => event(new EventChanged($event->id)));
        }

        return $event;
    }

    public function handle(User $user, int $eventId, int $bookingId, bool $adoptSchedule = false): Event
    {
        $user = $user->canonical();
        abort_if($user->isBlocked() || $user->trashed(), 403);
        $referenceEvent = $this->events($user)->findOrFail($eventId);
        $reference = $this->bookingsForEvent($user, $referenceEvent)->findOrFail($bookingId);

        return DB::transaction(function () use ($user, $eventId, $bookingId, $reference, $adoptSchedule): Event {
            // Same venue lock as the rental lifecycle. A draft can have no venue yet.
            Venue::query()->whereKey($reference->venue_id)->lockForUpdate()->firstOrFail();
            $event = $this->events($user)->lockForUpdate()->findOrFail($eventId);
            $booking = $this->bookingsForEvent($user, $event)->lockForUpdate()->findOrFail($bookingId);
            $external = $booking->flow === VenueExternalRentalRecords::FLOW;
            if ($external) {
                // Venue lock serializes metadata updates and cancellation. Recheck
                // the renter association and exact interval, never adopt a schedule.
                $record = VenueExternalRentalRecord::query()->where('venue_booking_id', $booking->id)->lockForUpdate()->firstOrFail();
                abort_unless($record->renter_kind === 'user' && $user->isConfirmed() && ! $user->isAnonymized()
                    && in_array((int) $record->renter_user_id, $user->identityIds(), true), 403);
                if (! $this->matches($event, $booking)
                    || ($event->planned_booking_scope ?? VenueBookingScopeEnum::WHOLE) !== $booking->scope
                    || $booking->venue_court_id === null) {
                    throw ValidationException::withMessages(['link' => 'Параметры внешней аренды и мероприятия должны совпадать.']);
                }
            }
            abort_unless($booking->venue_id === $reference->venue_id, 409);
            if ((int) $event->booking_id === $bookingId && (int) $booking->event_id === $eventId) {
                return $event;
            }
            if ($event->booking_id !== null || $event->booking()->exists() || $booking->event_id !== null
                || Event::withTrashed()->where('booking_id', $bookingId)->exists()) {
                throw ValidationException::withMessages(['link' => 'Мероприятие или аренда уже связаны с другой записью.']);
            }
            if ($event->trainingSession()->exists()) {
                throw ValidationException::withMessages(['link' => 'Арендой связанного занятия нужно управлять через секцию.']);
            }
            if (! $this->matches($event, $booking)) {
                if (! $adoptSchedule || ! $event->isPreparationDraft()) {
                    throw ValidationException::withMessages(['link' => 'Место, зал или время не совпадают. Согласуйте расписание мероприятия перед привязкой.']);
                }
                $timezone = config('app.timezone');
                $courtId = $booking->venue_court_id;
                if ($courtId === null && $booking->venue->courts()->count() === 1) {
                    $courtId = $booking->venue->courts()->value('id');
                }
                $event->forceFill([
                    'venue_id' => $booking->venue_id, 'venue_court_id' => $courtId,
                    'starts_at' => $booking->starts_at, 'ends_at' => $booking->ends_at,
                    'proposed_time_options' => [['starts_at' => $booking->starts_at->setTimezone($timezone)->format('Y-m-d\TH:i'),
                        'duration_minutes' => (int) $booking->starts_at->diffInMinutes($booking->ends_at)]],
                    'time_confirmed' => false,
                    'participation_confirmation_version' => $event->participation_confirmation_version + 1,
                    'draft_rental_estimate' => null,
                    'draft_applied_sections' => array_values(array_diff($event->draft_applied_sections ?? [], ['schedule', 'rental'])),
                ]);
                $event->participants()->update(['confirmation_version' => $event->participation_confirmation_version]);
            }
            return $this->persistLink($event, $booking, $external);
        }, 3);
    }
}
