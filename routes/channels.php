<?php

use App\Modules\Identity\Domain\Models\User;
use App\Modules\Notification\Infrastructure\Broadcasting\ConversationChannel;
use App\Modules\Notification\Infrastructure\Broadcasting\UserNotificationChannel;
use App\Modules\VenueBooking\Infrastructure\Broadcasting\VenueBookingChannel;
use App\Modules\VenueBooking\Infrastructure\Broadcasting\VenueBookingConversationChannel;
use Illuminate\Support\Facades\Broadcast;

// Reserved reusable private channel for notifications and account-scoped updates.
Broadcast::channel('users.{id}', UserNotificationChannel::class);
Broadcast::channel('event-invitation-history.{eventId}.managers', static function (User $user, int $eventId): bool {
    $event = \App\Modules\Event\Domain\Models\Event::query()->find($eventId);
    return config('features.invitations.event_participation') && $event !== null
        && app(\App\Modules\Invitation\Application\Services\EventInvitationLinkHistory::class)->canManage($event, $user);
});
Broadcast::channel('event-invitation-history.{eventId}.issuer.{issuerId}', static function (User $user, int $eventId, int $issuerId): bool {
    $event = \App\Modules\Event\Domain\Models\Event::query()->find($eventId);
    return $event !== null && (int) $user->canonical()->id === $issuerId
        && app(\App\Modules\Invitation\Application\Services\EventInvitationLinkHistory::class)->canOpenWorkspace($event, $user);
});
Broadcast::channel('venue-bookings.{publicId}', VenueBookingChannel::class);
Broadcast::channel('venue-booking-conversations.{publicId}', VenueBookingConversationChannel::class);
Broadcast::channel('rental-conversations.{publicId}.{userId}', \App\Modules\VenueBooking\Infrastructure\Broadcasting\RentalConversationEdgeChannel::class);

// Server-authorized subscriptions; events themselves never include private bodies.
Broadcast::channel('request-threads.{id}', static fn (User $user, string $id): bool => app(ConversationChannel::class)->profile($user, $id));
Broadcast::channel('direct-conversations.{id}', static fn (User $user, string $id): bool => app(ConversationChannel::class)->direct($user, $id));

Broadcast::channel('support-tickets.{id}', static fn (User $user, string $id): bool => app(ConversationChannel::class)->support($user, $id));
Broadcast::channel('operator-conversations.{id}', static fn (User $user, string $id): bool => app(ConversationChannel::class)->operator($user, $id));
// Page-change events contain no URLs. Only the assigned operator may subscribe.
Broadcast::channel('operator-presence.{userId}', \App\Modules\Portal\Infrastructure\Broadcasting\OperatorPresenceChannel::class);

Broadcast::channel('game-invitation-threads.{id}', static fn (User $user, string $id): bool => app(ConversationChannel::class)->gameInvitation($user, $id));

Broadcast::channel('duplicate-verification-threads.{id}', static function (User $user, string $id): bool {
    $thread = \App\Modules\Notification\Domain\Models\RequestThread::query()->find($id);

    return $thread !== null && app(\App\Modules\Identity\Application\Services\UserDuplicateVerificationConversation::class)->canRead($user, $thread);
});
