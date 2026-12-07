<?php

namespace App\Modules\VenueBooking\Application\UseCases;

use App\Modules\Event\Application\Services\EventManagementAccess;
use App\Modules\Event\Application\Services\VenueEventAvailability;
use App\Modules\Event\Domain\Enums\EventResponsibilityPermissionEnum;
use App\Modules\Event\Domain\Enums\VenueBookingScopeEnum;
use App\Modules\Event\Domain\Enums\VenueBookingStatusEnum;
use App\Modules\Event\Domain\Events\BookedEventRescheduled;
use App\Modules\Event\Domain\Events\EventChanged;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Identity\Domain\Enums\UserSystemRoleEnum;
use App\Modules\Identity\Domain\Models\Actor;
use App\Modules\Venue\Domain\Models\Venue;
use App\Modules\Venue\Domain\Models\VenueCourt;
use App\Modules\VenueBooking\Application\Services\VenueBookingConflictService;
use App\Modules\VenueBooking\Application\Services\CalendarRentalReschedule;
use App\Modules\VenueBooking\Domain\Exceptions\VenueBookingTransitionException;
use App\Modules\VenueBooking\Domain\Models\VenueBooking;
use App\Support\Features\FeatureFlags;
use App\Support\Features\VenueRentalFeature;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final readonly class RescheduleBookedEventHandler
{
    public function __construct(
        private EventManagementAccess $eventAccess,
        private VenueEventAvailability $availability,
        private VenueBookingConflictService $conflicts,
        private FeatureFlags $features,
        private CalendarRentalReschedule $calendar,
    ) {}

    public function handle(
        int $bookingId,
        int $eventId,
        Actor $actor,
        int $venueId,
        CarbonImmutable $startsAt,
        int $durationMinutes,
        VenueBookingScopeEnum $scope,
        ?string $emergencyReason = null,
        ?int $venueCourtId = null,
        ?int $expectedVersion = null,
    ): Event {
        $this->features->ensureEnabled(VenueRentalFeature::BOOKING_EVENTS);
        if ($expectedVersion === null || $expectedVersion < 1) {
            throw new VenueBookingTransitionException('Не указана актуальная версия брони.', 'BOOKING_VERSION_CONFLICT');
        }
        if ($durationMinutes < 1 || $durationMinutes > 1440 || ! $startsAt->isFuture()) {
            throw new VenueBookingTransitionException('Некорректный интервал переноса.', 'INVALID_RESCHEDULE_INTERVAL');
        }
        $reference = Event::query()->findOrFail($eventId);
        if ($reference->booking_id === null || $reference->booking_id !== $bookingId) {
            throw new VenueBookingTransitionException('Мероприятие не связано с новой бронью.', 'BOOKING_EVENT_NOT_LINKED');
        }
        $bookingReference = VenueBooking::query()->findOrFail($reference->booking_id);
        $venueIds = collect([$bookingReference->venue_id, $venueId])->unique()->sort()->values();

        return DB::transaction(function () use ($eventId, $bookingReference, $venueId, $venueIds, $startsAt, $durationMinutes, $scope, $actor, $emergencyReason, $venueCourtId, $expectedVersion): Event {
            $venues = Venue::query()->whereKey($venueIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $targetVenue = $venues->get($venueId);
            if (! $targetVenue instanceof Venue) {
                throw new VenueBookingTransitionException('Площадка недоступна.', 'VENUE_UNAVAILABLE');
            }

            // Authorization precedes availability/conflict inspection.
            $event = Event::query()->lockForUpdate()->findOrFail($eventId);
            $booking = VenueBooking::query()->lockForUpdate()->findOrFail($bookingReference->id);
            if ($event->booking_id !== $booking->id || $booking->status !== VenueBookingStatusEnum::CONFIRMED
                || (int) $booking->venue_id !== (int) $bookingReference->venue_id) {
                throw new VenueBookingTransitionException('Связанная бронь уже изменилась.', 'BOOKING_VERSION_CONFLICT');
            }
            $actor->load('user');
            if (! $this->eventAccess->allows($event, $actor, EventResponsibilityPermissionEnum::UPDATE_EVENT)) {
                throw new VenueBookingTransitionException('Недостаточно прав для переноса брони.', 'BOOKING_FORBIDDEN');
            }
            $isRequester = $actor->user_id === $booking->requester_user_id;
            $isSuperadmin = $actor->user?->hasSystemRole(UserSystemRoleEnum::SUPERADMIN) ?? false;
            if (! $isRequester && ! $isSuperadmin) {
                throw new VenueBookingTransitionException('Недостаточно прав для переноса брони.', 'BOOKING_FORBIDDEN');
            }
            if ($isSuperadmin && ! $isRequester && trim((string) $emergencyReason) === '') {
                throw new VenueBookingTransitionException('Для аварийного переноса нужна причина.', 'EMERGENCY_REASON_REQUIRED');
            }
            if ($booking->optimistic_version !== $expectedVersion) {
                throw new VenueBookingTransitionException('Бронь изменилась. Откройте актуальную карточку.', 'BOOKING_VERSION_CONFLICT');
            }

            $targetCourtId = $venueCourtId;
            if ($targetCourtId === null && $venueId === (int) $bookingReference->venue_id) {
                $targetCourtId = $bookingReference->venue_court_id === null
                    ? null
                    : (int) $bookingReference->venue_court_id;
            }
            $targetCourt = $targetCourtId !== null
                ? VenueCourt::query()
                    ->where('venue_id', $targetVenue->id)
                    ->whereKey($targetCourtId)
                    ->lockForUpdate()->first()
                : ($targetVenue->primaryCourt()->first() ?? $targetVenue->courts()->first());

            if ($targetCourt === null) {
                throw new VenueBookingTransitionException('Выбранный зал недоступен.', 'BOOKING_COURT_UNAVAILABLE');
            }

            // Every caller must satisfy the same commercial and version guard.
            $this->calendar->assertTarget($booking, $event, $actor, $targetVenue, $targetCourt,
                $startsAt, $durationMinutes, $scope, $expectedVersion);
            $endsAt = $startsAt->addMinutes($durationMinutes);
            $candidate = $booking->replicate();
            $candidate->id = $bookingReference->id;
            $candidate->forceFill([
                'venue_id' => $venueId,
                'venue_court_id' => $targetCourt->id,
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'scope' => $scope,
            ]);
            $this->conflicts->lockAndAssertAvailable($targetVenue, $candidate);
            $this->availability->assertAvailable(
                $targetVenue,
                $startsAt,
                $endsAt,
                $bookingReference->id,
                scope: $scope,
                court: $targetCourt,
                allowEndAtMidnight: $booking->flow === 'rental',
            );

            if ($booking->venue_id === $venueId
                && (int) $booking->venue_court_id === (int) $targetCourt->id
                && $booking->scope === $scope
                && $booking->starts_at->equalTo($startsAt)
                && $booking->ends_at->equalTo($endsAt)) {
                return $event;
            }

            $previous = [
                'venue_id' => $booking->venue_id,
                'venue_court_id' => $booking->venue_court_id,
                'starts_at' => $booking->starts_at->toIso8601String(),
                'ends_at' => $booking->ends_at->toIso8601String(),
                'scope' => $booking->scope?->value,
            ];
            $nextVersion = $booking->optimistic_version + 1;
            $booking->forceFill([
                'venue_id' => $venueId,
                'venue_court_id' => $targetCourt->id,
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'scope' => $scope,
                'optimistic_version' => $nextVersion,
            ])->save();
            $booking->transitions()->create([
                'from_status' => $booking->status,
                'to_status' => $booking->status,
                'actor_id' => $actor->id,
                'reason' => $emergencyReason,
                'metadata' => ['operation' => 'rescheduled', 'previous' => $previous],
                'booking_version' => $nextVersion,
            ]);
            $event->venueRevisions()->create([
                'revision' => (int) $event->venueRevisions()->max('revision') + 1,
                'changed_by_actor_id' => $actor->id,
                'previous_venue_id' => $event->venue_id,
                'next_venue_id' => $venueId,
                'previous_court_id' => $event->venue_court_id,
                'next_court_id' => $targetCourt->id,
                'previous_scope' => $previous['scope'],
                'next_scope' => $scope->value,
                'previous_starts_at' => $event->starts_at,
                'previous_ends_at' => $event->ends_at,
                'next_starts_at' => $startsAt,
                'next_ends_at' => $endsAt,
                'reason' => $emergencyReason,
            ]);
            $event->forceFill([
                'venue_id' => $venueId,
                'venue_court_id' => $targetCourt->id,
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'planned_booking_scope' => $scope,
                'booking_snapshot' => array_replace($event->booking_snapshot ?? [], [
                    'venue_court_id' => $targetCourt->id, 'scope' => $scope->value,
                    'starts_at' => $startsAt->toIso8601String(), 'ends_at' => $endsAt->toIso8601String(),
                ]),
                'participation_confirmation_version' => $event->participation_confirmation_version + 1,
            ])->save();
            DB::afterCommit(static function () use ($event, $booking): void {
                event(new BookedEventRescheduled($event->id, $booking->id));
                event(new EventChanged($event->id));
            });

            return $event->fresh(['sourceBooking', 'venue', 'court']);
        }, 3);
    }
}
