<?php

namespace App\Modules\VenueBooking\Infrastructure\Listeners;

use App\Modules\Identity\Domain\Models\User;
use App\Modules\Notification\Application\DTO\CreateUserNotificationDTO;
use App\Modules\Notification\Application\UseCases\CreateUserNotificationHandler;
use App\Modules\Notification\Domain\Enums\UserNotificationDeliveryCategoryEnum;
use App\Modules\Notification\Domain\Enums\UserNotificationSourceEnum;
use App\Modules\Notification\Domain\Enums\UserNotificationTypeEnum;
use App\Modules\Venue\Application\Services\VenueMembershipAccess;
use App\Modules\Venue\Domain\Enums\VenuePermissionEnum;
use App\Modules\VenueBooking\Domain\Enums\VenueBookingPartyRole;
use App\Modules\VenueBooking\Domain\Events\VenueBookingCancelled;
use App\Modules\VenueBooking\Domain\Events\VenueBookingConfirmed;
use App\Modules\VenueBooking\Domain\Events\VenueBookingExpired;
use App\Modules\VenueBooking\Domain\Events\VenueBookingHeld;
use App\Modules\VenueBooking\Domain\Events\VenueBookingRejected;
use App\Modules\VenueBooking\Domain\Events\VenueBookingRequested;
use App\Modules\VenueBooking\Domain\Models\VenueBooking;

final readonly class NotifyVenueBookingLifecycleRecipients
{
    public function __construct(
        private CreateUserNotificationHandler $notifications,
        private VenueMembershipAccess $memberships,
    ) {}

    public function handle(
        VenueBookingRequested|VenueBookingHeld|VenueBookingConfirmed|VenueBookingRejected|VenueBookingCancelled|VenueBookingExpired $event,
    ): void {
        $booking = VenueBooking::query()
            ->with(['venue', 'requester', 'parties', 'latestTransition'])
            ->find($event->bookingId);

        if ($booking === null || $booking->venue === null) {
            return;
        }

        [$source, $title, $body] = match ($event::class) {
            VenueBookingRequested::class => [
                UserNotificationSourceEnum::VENUE_BOOKING_REQUESTED,
                'Новая заявка на аренду',
                "Получена новая заявка на аренду площадки «{$booking->venue->name}».",
            ],
            VenueBookingHeld::class => [
                UserNotificationSourceEnum::VENUE_BOOKING_HELD,
                'Заявка на аренду принята',
                "Представитель площадки «{$booking->venue->name}» принял заявку в работу.",
            ],
            VenueBookingConfirmed::class => [
                UserNotificationSourceEnum::VENUE_BOOKING_CONFIRMED,
                'Аренда подтверждена',
                "Бронирование площадки «{$booking->venue->name}» подтверждено.",
            ],
            VenueBookingRejected::class => [
                UserNotificationSourceEnum::VENUE_BOOKING_REJECTED,
                'Заявка на аренду отклонена',
                "Заявка на аренду площадки «{$booking->venue->name}» отклонена.",
            ],
            VenueBookingCancelled::class => [
                UserNotificationSourceEnum::VENUE_BOOKING_CANCELLED,
                'Заявка на аренду отменена',
                "Заявка на аренду площадки «{$booking->venue->name}» отменена.",
            ],
            VenueBookingExpired::class => [
                UserNotificationSourceEnum::VENUE_BOOKING_EXPIRED,
                'Заявка на аренду истекла',
                "Срок действия заявки на аренду площадки «{$booking->venue->name}» истёк.",
            ],
        };

        if (in_array($event::class, [VenueBookingRejected::class, VenueBookingCancelled::class], true)
            && filled($booking->latestTransition?->reason)) {
            $body .= ' Причина: '.$booking->latestTransition->reason;
        }

        foreach ($this->recipientIds($booking, $event) as $userId) {
            $this->notifications->handle(new CreateUserNotificationDTO(
                userId: $userId,
                type: UserNotificationTypeEnum::SYSTEM,
                title: $title,
                body: $body,
                actionUrl: $booking->preRequest !== null
                    ? route('account.notifications.threads.pre-request', $booking->preRequest, false)
                    : route('account.notifications.threads.booking', $booking, false),
                actionText: 'Открыть заявку',
                payload: [
                    'source' => $source->value,
                    'delivery_category' => UserNotificationDeliveryCategoryEnum::REQUEST->value,
                    'booking_id' => $booking->public_id,
                    'venue_id' => $booking->venue_id,
                ],
            ));
        }
    }

    /** @return list<int> */
    private function recipientIds(VenueBooking $booking, object $event): array
    {
        $court = $event instanceof VenueBookingRequested && $booking->venue_court_id !== null
            ? $booking->venue->courts()->find($booking->venue_court_id) : null;
        if ($event instanceof VenueBookingRequested && $booking->venue_court_id !== null && $court === null) {
            return [];
        }

        $ids = match ($event::class) {
            VenueBookingRequested::class => $court === null
                ? $this->memberships->allowedUserIdsForVenue(
                    $booking->venue,
                    VenuePermissionEnum::VIEW_BOOKING_REQUESTS,
                )
                : $this->memberships->allowedUserIdsForCourt(
                    $court,
                    VenuePermissionEnum::VIEW_BOOKING_REQUESTS,
                ),
            VenueBookingCancelled::class => [
                $booking->requester_user_id,
                ...$booking->parties
                    ->where('role', VenueBookingPartyRole::VENUE_REPRESENTATIVE)
                    ->pluck('user_id')
                    ->all(),
            ],
            default => [$booking->requester_user_id],
        };

        return User::query()
            ->whereIn('id', collect($ids)->filter()->map(fn ($id) => (int) $id)->unique()->all())
            ->get()
            ->map(fn (User $user): User => $user->canonical())
            ->when($event instanceof VenueBookingRequested, fn ($users) => $users->filter(
                fn (User $user): bool => $user->isConfirmed() && ! $user->isBlocked()
                    && ! $user->trashed() && ! $user->isAnonymized()
                    && ($court === null
                        ? $this->memberships->allows($user, $booking->venue, VenuePermissionEnum::VIEW_BOOKING_REQUESTS)
                        : $this->memberships->allowsForCourt($user, $court, VenuePermissionEnum::VIEW_BOOKING_REQUESTS)),
            ))
            ->map(fn (User $user): int => (int) $user->id)
            ->unique()
            ->values()
            ->all();
    }
}
