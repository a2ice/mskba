<?php

namespace App\Modules\VenueBooking\Application\Services;

use App\Modules\Event\Domain\Enums\VenueBookingStatusEnum;
use App\Modules\Identity\Domain\Models\Actor;
use App\Modules\Venue\Domain\Models\Venue;
use App\Modules\VenueBooking\Domain\Enums\VenueBookingPaymentState;
use App\Modules\VenueBooking\Domain\Exceptions\VenueBookingTransitionException;
use App\Modules\VenueBooking\Domain\Models\VenueBooking;
use App\Modules\VenueBooking\Domain\Services\VenueBookingLifecycle;
use App\Support\Features\FeatureFlags;
use App\Support\Features\VenueRentalFeature;
use Carbon\CarbonImmutable;

/**
 * Read-only assessment for the customer's cancellation dialog.
 * A successful preview is never a permission token. Repeat within the final
 * command's transaction, after locking the venue and booking and before writes.
 */
final readonly class RentalCancellationAssessment
{
    public function __construct(
        private LockedVenueBooking $lockedBooking,
        private VenueBookingAuthorization $authorization,
        private VenueBookingLifecycle $lifecycle,
        private FeatureFlags $features,
    ) {}

    /** @return array{mode: string, version: int, code: ?string, reason: ?string} */
    public function handle(int $bookingId, Actor $actor, ?int $expectedVersion = null): array
    {
        $this->features->ensureEnabled(VenueRentalFeature::RENTAL_FLOW);

        return $this->lockedBooking->run($bookingId, fn (VenueBooking $booking, Venue $venue): array =>
            $this->withinLock($booking, $venue, $actor, $expectedVersion));
    }

    /** Caller must hold the venue and booking locks and use a fresh booking. */
    public function withinLock(VenueBooking $booking, Venue $venue, Actor $actor, ?int $expectedVersion = null): array
    {
        $this->features->ensureEnabled(VenueRentalFeature::RENTAL_FLOW);
        $user = $actor->user?->canonical();
        if ($user === null || ! $user->isConfirmed() || $user->isBlocked() || $user->trashed()
            || (int) $actor->user_id !== (int) $booking->requester_user_id) {
            throw new VenueBookingTransitionException('Недостаточно прав для отмены аренды.', 'BOOKING_FORBIDDEN');
        }

        $this->authorization->assertCanCancel($actor, $booking, $venue);
        $now = CarbonImmutable::now();

        try {
            if ($booking->flow !== 'rental' || (int) $venue->id !== (int) $booking->venue_id) {
                throw new VenueBookingTransitionException('Для этой записи используется другой сценарий отмены.', 'CANCELLATION_UNAVAILABLE');
            }
            $this->lifecycle->assertCanCancel($booking, $now, $expectedVersion);
            if ($booking->starts_at->lessThanOrEqualTo($now)) {
                throw new VenueBookingTransitionException('Время аренды уже наступило.', 'CANCELLATION_WINDOW_CLOSED');
            }
            if ($booking->status === VenueBookingStatusEnum::HELD
                && ($booking->effective_protection_until === null || $booking->effective_protection_until->lessThanOrEqualTo($now))) {
                throw new VenueBookingTransitionException('Срок удержания истёк. Обновите заявку.', 'HOLD_EXPIRED');
            }
        } catch (VenueBookingTransitionException $exception) {
            return ['mode' => 'unavailable', 'version' => $booking->optimistic_version,
                'code' => $exception->errorCode, 'reason' => $exception->getMessage()];
        }

        $requiresAgreement = $booking->status === VenueBookingStatusEnum::CONFIRMED
            || $this->hasPaymentOrObligation($booking);

        return ['mode' => $requiresAgreement ? 'request_cancellation' : 'withdraw',
            'version' => $booking->optimistic_version, 'code' => null, 'reason' => null];
    }

    private function hasPaymentOrObligation(VenueBooking $booking): bool
    {
        $reviewStates = [VenueBookingPaymentState::CLAIMED, VenueBookingPaymentState::CONFIRMED, VenueBookingPaymentState::DISPUTED];
        if (in_array($booking->payment_state, $reviewStates, true)) {
            return true;
        }

        $attempt = $booking->paymentAttempt()->first();
        if ($attempt !== null && (in_array($attempt->status, $reviewStates, true)
            || filled($attempt->provider_reference))) {
            return true;
        }

        // Zero-value settled invoices are not payments. Postpay is an obligation,
        // and any recorded positive payment requires review, regardless of status.
        return $booking->invoices()->where(function ($query): void {
            $query->whereIn('status', ['claimed', 'postpay'])
                ->orWhere(fn ($paid) => $paid->where('status', 'paid')->where('amount_minor', '>', 0))
                ->orWhereHas('payments', fn ($payment) => $payment->where('amount_minor', '>', 0));
        })->exists();
    }
}
