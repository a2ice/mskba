<?php

namespace App\Modules\VenueBooking\Application\UseCases;

use App\Modules\Event\Application\Services\EventManagementAccess;
use App\Modules\Event\Domain\Enums\EventResponsibilityPermissionEnum;
use App\Modules\Event\Domain\Enums\VenueBookingScopeEnum;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Identity\Domain\Enums\UserSystemRoleEnum;
use App\Modules\Identity\Domain\Models\Actor;
use App\Modules\VenueBooking\Domain\Exceptions\VenueBookingTransitionException;
use App\Modules\VenueBooking\Domain\Models\VenueBooking;
use App\Support\Features\FeatureFlags;
use App\Support\Features\VenueRentalFeature;
use Carbon\CarbonImmutable;

/** Compatibility rejection only. Replacement of A with B belongs to #1285. */
final readonly class RescheduleBookedEventHandler
{
    public function __construct(private EventManagementAccess $eventAccess, private FeatureFlags $features) {}

    public function rejectDirectMove(int $bookingId, int $eventId, Actor $actor): never
    {
        $this->features->ensureEnabled(VenueRentalFeature::BOOKING_EVENTS);
        $user = $actor->user?->canonical();
        $booking = VenueBooking::query()->findOrFail($bookingId);
        $event = Event::query()->findOrFail($eventId);
        if ($user === null || ! $user->isConfirmed() || $user->isBlocked() || $user->trashed() || $user->isAnonymized()
            || ($actor->user_id !== $booking->requester_user_id && ! $user->hasSystemRole(UserSystemRoleEnum::SUPERADMIN))
            || (int) $event->booking_id !== (int) $booking->id
            || ! $this->eventAccess->allows($event, $actor, EventResponsibilityPermissionEnum::UPDATE_EVENT)) {
            throw new VenueBookingTransitionException('Недостаточно прав для переноса брони.', 'BOOKING_FORBIDDEN');
        }

        throw new VenueBookingTransitionException(
            'Перенос подтверждённой аренды требует согласования новой аренды и условий расчёта. Прямое изменение брони недоступно.',
            'RENTAL_TRANSFER_REQUIRED',
        );
    }

    /** Retain the old signature so no caller can silently fall back to direct mutation. */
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
        $this->rejectDirectMove($bookingId, $eventId, $actor);
    }
}
