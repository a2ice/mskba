<?php

namespace App\Modules\Telegram\Application\Services;

use App\Modules\Event\Domain\Enums\EventStatusEnum;
use App\Modules\Event\Domain\Enums\EventTypeEnum;
use App\Modules\Event\Domain\Enums\EventVisibilityEnum;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Telegram\Domain\Models\TelegramAccount;

/** Narrow, internal exception for poll-created identities. Not authentication. */
final class TelegramPollRsvpEligibility
{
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
        return ! $event->trashed()
            && ! $event->isClosed()
            && $event->visibility === EventVisibilityEnum::PUBLIC
            && $event->status === EventStatusEnum::PUBLISHED
            && $event->type === EventTypeEnum::TRAINING
            && $event->starts_at !== null && $event->starts_at->isFuture()
            && $event->ends_at !== null && $event->ends_at->greaterThan($event->starts_at)
            && $event->time_confirmed === true
            && ! $event->is_paid
            && (int) $event->total_cost_minor === 0
            && (int) $event->participant_cost_minor === 0
            && $event->booking_id === null
            && ! $event->booking()->exists()
            && ! $event->sourceBooking()->exists()
            && ! $event->trainingSession()->exists()
            && ! $this->hasPendingExternalRental($event)
            && $event->primary_game_id === null
            && ! $event->games()->exists();
    }

    private function hasPendingExternalRental(Event $event): bool
    {
        return \App\Modules\VenueBooking\Domain\Models\VenueExternalRentalClaim::query()
            ->where('planned_event_id', $event->id)
            ->where('status', \App\Modules\VenueBooking\Domain\Enums\ExternalRentalClaimStatus::PENDING->value)
            ->exists();
    }
}
