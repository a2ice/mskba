<?php

namespace App\Modules\VenueBooking\Application\Queries;

use App\Modules\Event\Domain\Enums\VenueBookingStatusEnum;
use App\Modules\Identity\Domain\Models\Actor;
use App\Modules\Venue\Application\Services\VenueCommercialAccess;
use App\Modules\Venue\Application\Services\VenueMembershipAccess;
use App\Modules\Venue\Domain\Enums\VenuePermissionEnum;
use App\Modules\Venue\Domain\Models\Venue;
use App\Modules\Venue\Domain\Models\VenueCourt;
use App\Modules\VenueBooking\Application\Services\VenueBookingActionState;
use App\Modules\VenueBooking\Application\Services\VenueBookingAuthorization;
use App\Modules\VenueBooking\Application\Services\VenueBookingBackofficeAccess;
use App\Modules\VenueBooking\Application\Services\VenueRentalPreRequests;
use App\Modules\VenueBooking\Domain\Enums\VenueBookingPaymentState;
use App\Modules\VenueBooking\Domain\Enums\VenueRentalPreRequestStatus;
use App\Modules\VenueBooking\Domain\Exceptions\VenueBookingTransitionException;
use App\Modules\VenueBooking\Domain\Models\VenueBooking;
use App\Modules\VenueBooking\Domain\Models\VenueRentalPreRequest;
use App\Support\Features\FeatureFlags;
use App\Support\Features\VenueRentalFeature;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Private, on-demand interval context. Never include these descriptors in
 * the public grid or in the shared management schedule projection.
 */
final readonly class GetScheduleStudioRequests
{
    private const LIMIT = 100;

    public function __construct(
        private VenueCommercialAccess $commercial,
        private VenueMembershipAccess $memberships,
        private VenueBookingAuthorization $authorization,
        private VenueBookingActionState $actions,
        private VenueBookingBackofficeAccess $backoffice,
        private VenueRentalPreRequests $preRequests,
        private FeatureFlags $features,
    ) {}

    public function canDiscover(Venue $venue, ?VenueCourt $court, Actor $actor): bool
    {
        $user = $actor->user?->canonical();
        if (! $this->features->enabled(VenueRentalFeature::RENTAL_FLOW)
            || $user === null || ! $user->isConfirmed() || $user->isBlocked() || $user->trashed() || $user->isAnonymized()
            || ($court !== null && (int) $court->venue_id !== (int) $venue->id)) {
            return false;
        }
        $allows = fn (VenuePermissionEnum $permission): bool => $court === null
            ? $this->commercial->allows($user, $venue, $permission)
            : $this->commercial->allowsForCourt($user, $court, $permission);

        return $allows(VenuePermissionEnum::VIEW_BOOKING_REQUESTS) || $this->backoffice->canView($user)
            || $allows(VenuePermissionEnum::VIEW_EVENT_INTERESTS) || $allows(VenuePermissionEnum::PROPOSE_EVENT_BOOKING)
            || $this->memberships->hasActiveVenueManagementRole($user, $venue);
    }

    public function handle(Venue $venue, ?VenueCourt $court, Actor $actor, string $date, int $start, int $end): array
    {
        $this->features->ensureEnabled(VenueRentalFeature::RENTAL_FLOW);
        $user = $actor->user?->canonical();
        abort_unless($user !== null && $this->canDiscover($venue, $court, $actor), 403);
        abort_if($court !== null && (int) $court->venue_id !== (int) $venue->id, 404);

        $allows = fn (VenuePermissionEnum $permission): bool => $court === null
            ? $this->commercial->allows($user, $venue, $permission)
            : $this->commercial->allowsForCourt($user, $court, $permission);
        $canViewBookings = $allows(VenuePermissionEnum::VIEW_BOOKING_REQUESTS) || $this->backoffice->canView($user);
        $canViewInquiries = $canViewBookings || $allows(VenuePermissionEnum::VIEW_EVENT_INTERESTS)
            || $allows(VenuePermissionEnum::PROPOSE_EVENT_BOOKING)
            || $this->memberships->hasActiveVenueManagementRole($user, $venue);
        abort_unless($canViewBookings || $canViewInquiries, 403);

        $timezone = config('app.timezone');
        $day = CarbonImmutable::createFromFormat('!Y-m-d', $date, $timezone);
        if ($start < 0 || $end > 1440 || $end <= $start
            || $day->addDay()->getTimestamp() - $day->getTimestamp() !== 86400) {
            throw ValidationException::withMessages(['end' => 'Выберите корректный интервал в пределах одного дня.']);
        }
        // Match ManagementScheduleProjection and the current native booking
        // storage convention. ISO timestamps in the response are UTC.
        $storageTimezone = config('app.timezone', 'UTC');
        $from = $day->addMinutes($start)->setTimezone($storageTimezone);
        $until = $day->addMinutes($end)->setTimezone($storageTimezone);

        $bookings = [];
        if ($canViewBookings) {
            $query = VenueBooking::query()->where('venue_id', $venue->id)
                ->when($court !== null, fn ($q) => $q->where(fn ($q) =>
                    $q->whereNull('venue_court_id')->orWhere('venue_court_id', $court->id)))
                ->whereNotNull('public_id')
                ->whereIn('status', [...VenueBookingStatusEnum::occupyingValues(), VenueBookingStatusEnum::REQUESTED->value])
                ->where('starts_at', '<', $until)->where('ends_at', '>', $from);

            foreach ($query->lazyById(100) as $booking) {
                $booking->setRelation('venue', $venue);
                if (! $this->permitted(fn () => $this->authorization->assertCanView($actor, $booking, $venue))) {
                    continue;
                }
                $bookings[] = $this->bookingDescriptor($booking, $actor);
                $this->guardSize(count($bookings));
            }
        }

        $inquiries = [];
        if ($canViewInquiries) {
            $query = VenueRentalPreRequest::query()->where('venue_id', $venue->id)
                ->when($court !== null, fn ($q) => $q->where('venue_court_id', $court->id))
                ->where('status', VenueRentalPreRequestStatus::ACTIVE->value)
                ->where('starts_at', '<', $until)->where('ends_at', '>', $from);

            foreach ($query->lazyById(100) as $pre) {
                $pre->setRelation('venue', $venue);
                if (! $this->preRequests->can($user, $pre)) {
                    continue;
                }
                $inquiries[] = [
                    'inquiry_id' => $pre->public_id,
                    'court_id' => $pre->venue_court_id,
                    'scope' => $pre->scope?->value,
                    'starts_at' => $pre->starts_at->utc()->toIso8601String(),
                    'ends_at' => $pre->ends_at->utc()->toIso8601String(),
                    'status' => $pre->status->value,
                    'details_url' => route('account.venue-pre-requests.show', $pre, false),
                ];
                $this->guardSize(count($inquiries));
            }
        }

        return [
            'venue_id' => $venue->id, 'court_id' => $court?->id,
            'date' => $date, 'start' => $start, 'end' => $end, 'timezone' => $timezone,
            'bookings' => $bookings, 'inquiries' => $inquiries,
        ];
    }

    /** Viewer-specific aggregate, deliberately outside the schedule version hash. */
    public function inquiryCounts(Venue $venue, ?VenueCourt $court, Actor $actor, array $projection): ?array
    {
        if (! $this->features->enabled(VenueRentalFeature::RENTAL_FLOW)) {
            return null;
        }
        $user = $actor->user?->canonical();
        if ($user === null || ! $user->isConfirmed() || $user->isBlocked() || $user->trashed() || $user->isAnonymized()
            || ($court !== null && (int) $court->venue_id !== (int) $venue->id)) {
            return null;
        }
        $allows = fn (VenuePermissionEnum $permission): bool => $court === null
            ? $this->commercial->allows($user, $venue, $permission)
            : $this->commercial->allowsForCourt($user, $court, $permission);
        if (! ($allows(VenuePermissionEnum::VIEW_BOOKING_REQUESTS) || $this->backoffice->canView($user)
            || $allows(VenuePermissionEnum::VIEW_EVENT_INTERESTS) || $allows(VenuePermissionEnum::PROPOSE_EVENT_BOOKING)
            || $this->memberships->hasActiveVenueManagementRole($user, $venue))) {
            return null;
        }
        $timezone = $projection['timezone'];
        $first = CarbonImmutable::createFromFormat('!Y-m-d', $projection['from'], $timezone);
        $last = CarbonImmutable::createFromFormat('!Y-m-d', $projection['to'], $timezone)->addDay();
        $storage = config('app.timezone', 'UTC');
        $step = (int) $projection['step'];
        $query = VenueRentalPreRequest::query()->where('venue_id', $venue->id)
            ->when($court !== null, fn ($q) => $q->where('venue_court_id', $court->id))
            ->where('status', VenueRentalPreRequestStatus::ACTIVE->value)
            ->where('starts_at', '<', $last->setTimezone($storage))
            ->where('ends_at', '>', $first->setTimezone($storage))->with('court');
        $counts = [];
        $scanned = 0;
        foreach ($query->lazyById(100) as $pre) {
            // Never return partial or misleading counts on a very dense range.
            if (++$scanned > 2000) {
                return null;
            }
            $pre->setRelation('venue', $venue);
            if (! $this->preRequests->can($user, $pre)) {
                continue;
            }
            $start = max($first->getTimestamp(), $pre->starts_at->getTimestamp());
            $end = min($last->getTimestamp(), $pre->ends_at->getTimestamp());
            $seconds = $step * 60;
            $offset = intdiv($start - $first->getTimestamp(), $seconds);
            for ($timestamp = $first->getTimestamp() + $offset * $seconds; $timestamp < $end; $timestamp += $seconds) {
                $local = CarbonImmutable::createFromTimestamp($timestamp, $timezone);
                $date = $local->toDateString();
                $minute = $local->hour * 60 + $local->minute;
                $counts[$date][$minute] = ($counts[$date][$minute] ?? 0) + 1;
            }
        }
        return $counts;
    }

    private function bookingDescriptor(VenueBooking $booking, Actor $actor): array
    {
        $state = $this->actions->for($booking, $actor);
        // An owner who is also the requester must still use the customer
        // workflow for their own rental. The drawer is not a withdrawal API.
        $manager = $booking->flow === 'rental' && (int) $actor->user_id !== (int) $booking->requester_user_id
            && collect($state)->contains(fn (array $action) => ($action['allowed'] ?? false)
                || (isset($action['reason']) && $action['reason'] !== 'BOOKING_FORBIDDEN'));
        $direct = [];
        $fallback = [];
        if ($manager) {
            foreach (['accept', 'reject', 'confirm', 'cancel'] as $action) {
                if (($action === 'cancel' && $booking->status === VenueBookingStatusEnum::REQUESTED)
                    || ! ($state[$action]['allowed'] ?? false)) {
                    continue;
                }
                if ($action === 'cancel' && ! $this->simpleCancellation($booking)) {
                    $fallback[$action] = 'Откройте карточку аренды для проверки условий и последствий отмены.';
                    continue;
                }
                $direct[$action] = route('account.venue-bookings.'.$action, $booking, false);
            }
        }
        $conversation = null;
        $canWrite = false;
        if ($this->features->enabled(VenueRentalFeature::CONVERSATIONS)) {
            $canWrite = $this->permitted(fn () => $this->authorization->assertCanWriteConversation($actor, $booking, $booking->venue));
            $conversation = ['index' => route('account.venue-bookings.conversation.index', $booking, false)];
            if ($canWrite) {
                $conversation['store'] = route('account.venue-bookings.conversation.store', $booking, false);
            }
        }

        return [
            'booking_id' => $booking->public_id, 'court_id' => $booking->venue_court_id,
            'channel' => $booking->flow === 'rental' ? 'mskba' : 'unknown',
            'scope' => $booking->scope?->value,
            'status' => $booking->status->value, 'status_label' => $booking->status->label(),
            'starts_at' => $booking->starts_at->utc()->toIso8601String(),
            'ends_at' => $booking->ends_at->utc()->toIso8601String(),
            'manager' => $manager,
            'can_write_conversation' => $canWrite,
            'fallback_actions' => (object) $fallback,
            'details_url' => route('account.venue-bookings.show', $booking, false),
            'urls' => [
                'status' => route('account.venue-bookings.status', $booking, false),
                'actions' => (object) $direct,
                'conversation' => $conversation,
            ],
        ];
    }

    // Conservative UI routing only, not a permission token. Complex
    // cancellation remains in the existing rental workflow. The command
    // handler always re-checks authorization, lifecycle and version.
    private function simpleCancellation(VenueBooking $booking): bool
    {
        return $booking->status === VenueBookingStatusEnum::HELD
            && $booking->payment_state === VenueBookingPaymentState::NOT_REQUIRED
            && data_get($booking->quote_snapshot, 'policy.requires_payment') === false
            && ! data_get($booking->quote_snapshot, 'policy.external_hold_required', false)
            && ! data_get($booking->quote_snapshot, 'policy.invoice_workflow', false)
            && $booking->pre_request_id === null
            && $booking->event_venue_interest_id === null
            && $booking->event_id === null
            && ! $booking->paymentAttempt()->exists()
            && ! $booking->externalHold()->exists()
            && ! $booking->invoices()->exists()
            && ! $booking->contributionCommitments()->exists();
    }

    private function permitted(callable $check): bool
    {
        try {
            $check();
            return true;
        } catch (VenueBookingTransitionException $exception) {
            if ($exception->errorCode !== 'BOOKING_FORBIDDEN') {
                throw $exception;
            }
        } catch (HttpExceptionInterface $exception) {
            if ($exception->getStatusCode() !== 403) {
                throw $exception;
            }
        }
        return false;
    }

    private function guardSize(int $count): void
    {
        if ($count > self::LIMIT) {
            throw ValidationException::withMessages(['end' => 'Слишком много доступных заявок. Сократите выбранный интервал.']);
        }
    }
}
