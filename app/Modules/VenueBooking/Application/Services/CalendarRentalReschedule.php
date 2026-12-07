<?php

namespace App\Modules\VenueBooking\Application\Services;

use App\Modules\Event\Application\Services\EventManagementAccess;
use App\Modules\Event\Domain\Enums\EventResponsibilityPermissionEnum;
use App\Modules\Event\Domain\Enums\EventStatusEnum;
use App\Modules\Event\Domain\Enums\VenueBookingScopeEnum;
use App\Modules\Event\Domain\Enums\VenueBookingStatusEnum;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Identity\Domain\Models\Actor;
use App\Modules\Venue\Application\Services\EffectiveCourtPolicy;
use App\Modules\Venue\Domain\Models\Venue;
use App\Modules\Venue\Domain\Models\VenueCourt;
use App\Modules\VenueBooking\Application\UseCases\QuoteVenueBookingHandler;
use App\Modules\VenueBooking\Domain\Enums\VenueBookingPaymentState;
use App\Modules\VenueBooking\Domain\Exceptions\VenueBookingPolicyException;
use App\Modules\VenueBooking\Domain\Exceptions\VenueBookingTransitionException;
use App\Modules\VenueBooking\Domain\Models\VenueBooking;
use App\Modules\VenueBooking\Domain\Models\VenueBookingPolicy;
use App\Modules\VenueIntegration\Domain\Models\VenueCourtExternalScheduleImport;
use Carbon\CarbonImmutable;

/** Self-service move of a free, native rental; never transfers a paid or external commitment. */
final readonly class CalendarRentalReschedule
{
    public function __construct(
        private EventManagementAccess $events,
        private EffectiveCourtPolicy $policies,
        private QuoteVenueBookingHandler $quotes,
    ) {}

    public function allows(VenueBooking $booking, Event $event, Actor $actor): bool
    {
        $user = $actor->user?->canonical();
        if ($user === null || ! $user->isConfirmed() || $user->isBlocked() || $user->trashed() || $user->isAnonymized()
            || (int) $actor->user_id !== (int) $booking->requester_user_id
            || $booking->flow !== 'rental' || $booking->status !== VenueBookingStatusEnum::CONFIRMED
            || (int) $event->booking_id !== (int) $booking->id || (int) $booking->event_id !== (int) $event->id
            || ! $booking->starts_at->isFuture() || ! in_array($event->status, [EventStatusEnum::DRAFT, EventStatusEnum::PUBLISHED], true)
            || $booking->scope !== VenueBookingScopeEnum::WHOLE
            || $booking->payment_state !== VenueBookingPaymentState::NOT_REQUIRED
            || data_get($booking->quote_snapshot, 'pricing.amount_minor') !== 0
            || data_get($booking->quote_snapshot, 'policy.requires_payment') !== false
            || data_get($booking->quote_snapshot, 'policy.requires_booking_approval') !== false
            || data_get($booking->quote_snapshot, 'policy.external_hold_required') !== false
            || $booking->pre_request_id !== null || $booking->event_venue_interest_id !== null
            || $event->booking_deferred
            || $booking->quote_id === null || $booking->policy_version_id === null
            || $booking->venue_court_id === null || ! $this->events->allows($event, $actor, EventResponsibilityPermissionEnum::UPDATE_EVENT)) {
            return false;
        }
        $venue = $booking->venue;
        $court = $booking->court;
        if ($venue === null || $court === null || (int) $court->venue_id !== (int) $venue->id
            || ! $venue->isPubliclyVisible() || ! $court->isPublished()
            || $venue->occupancy_requires_confirmation
            || $booking->externalHold()->exists() || $booking->invoices()->exists()
            || $booking->paymentAttempt()->exists() || $booking->attendanceRounds()->exists()
            || $booking->contributionCommitments()->exists() || $event->trainingSession()->exists()
            || \App\Modules\Coordination\Domain\Models\VenueRentalCoordination::query()
                ->where('venue_booking_id', $booking->id)->exists()
            || VenueCourtExternalScheduleImport::query()->where('venue_court_id', $court->id)->exists()) {
            return false;
        }
        $policy = VenueBookingPolicy::query()->where('venue_id', $venue->id)->where('active_marker', true)->first();
        if ($policy === null || (int) $policy->id !== (int) $booking->policy_version_id || $policy->external_hold_required) {
            return false;
        }
        $effective = $this->policies->resolve($venue, $court, $policy);

        return $effective['rental_enabled'] && ! $effective['requires_payment'] && ! $effective['requires_booking_approval'];
    }

    /** Called under the same venue/booking locks as the existing move command. */
    public function assertTarget(VenueBooking $booking, Event $event, Actor $actor, Venue $venue,
        VenueCourt $court, CarbonImmutable $start, int $duration, VenueBookingScopeEnum $scope, int $version): void
    {
        if ($booking->optimistic_version !== $version) {
            throw new VenueBookingTransitionException('Бронь изменилась. Откройте актуальную карточку.', 'BOOKING_VERSION_CONFLICT');
        }
        if (! $this->allows($booking, $event, $actor)
            || (int) $booking->venue_id !== (int) $venue->id || (int) $booking->venue_court_id !== (int) $court->id
            || $scope !== $booking->scope || $duration !== (int) $booking->starts_at->diffInMinutes($booking->ends_at)) {
            throw new VenueBookingTransitionException('Перенос требует отдельного согласования условий аренды.', 'RESCHEDULE_REQUIRES_AGREEMENT');
        }
        try {
            // A new, nonoverlapping interval must have current confirmed occupancy and zero current cost.
            $price = $this->quotes->preview($venue, $start, $duration, $scope, $actor->user, $court);
        } catch (VenueBookingPolicyException $exception) {
            throw new VenueBookingTransitionException($exception->getMessage(), 'RESCHEDULE_TARGET_UNAVAILABLE');
        }
        if ($price['amount_minor'] !== 0 || $price['currency'] !== data_get($booking->quote_snapshot, 'pricing.currency')
            || ! CarbonImmutable::parse($price['starts_at'])->equalTo($start)
            || ! CarbonImmutable::parse($price['ends_at'])->equalTo($start->addMinutes($duration))) {
            throw new VenueBookingTransitionException('Условия новой аренды изменились. Требуется отдельное согласование.', 'RESCHEDULE_REQUIRES_AGREEMENT');
        }
    }
}
