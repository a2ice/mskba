<?php

namespace App\Modules\Telegram\Application\Services;

use App\Modules\Event\Domain\Models\Event;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Telegram\Domain\Enums\TelegramPollParticipationPath;
use App\Modules\Telegram\Domain\Models\TelegramAccount;

/** Narrow, internal exception for poll-created identities. Not authentication. */
final class TelegramPollRsvpEligibility
{
    public function __construct(private readonly TelegramPollParticipationPolicy $participation) {}

    public function provisional(User $user): bool
    {
        if (! config('features.telegram.poll_provisional_identity')
            || $user->canonical_user_id !== null || $user->trashed()
            || $user->isBlocked() || $user->isAnonymized() || $user->isIdentityAuthenticationRevoked()
            || $user->personal_data_distribution_required_at === null
            || $user->personal_data_distribution_setup_completed_at !== null) {
            return false;
        }

        return TelegramAccount::query()->where('user_id', $user->id)->get()
            ->contains(fn (TelegramAccount $account): bool => ($account->raw_data['provisional_poll_identity'] ?? false) === true);
    }

    public function eligible(Event $event): bool
    {
        return ! $event->isClosed()
            && $this->participation->forEvent($event) === TelegramPollParticipationPath::EVENT_RSVP
            && ! $event->sourceBooking()->exists()
            && ! $event->trainingSession()->exists()
            && ! $this->hasPendingExternalRental($event);
    }

    private function hasPendingExternalRental(Event $event): bool
    {
        return \App\Modules\VenueBooking\Domain\Models\VenueExternalRentalClaim::query()
            ->where('planned_event_id', $event->id)
            ->where('status', \App\Modules\VenueBooking\Domain\Enums\ExternalRentalClaimStatus::PENDING->value)
            ->exists();
    }
}
