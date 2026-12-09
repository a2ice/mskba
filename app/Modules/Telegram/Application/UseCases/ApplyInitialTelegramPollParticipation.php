<?php

namespace App\Modules\Telegram\Application\UseCases;

use App\Modules\Event\Application\Services\EventIdentityParticipationService;
use App\Modules\Event\Application\UseCases\SetEventParticipationHandler;
use App\Modules\Event\Domain\Enums\EventParticipantStatusEnum;
use App\Modules\Event\Domain\Enums\EventStatusEnum;
use App\Modules\Event\Domain\Enums\EventTypeEnum;
use App\Modules\Event\Domain\Enums\EventVisibilityEnum;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Identity\Application\Services\ContextualActionIntents;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Telegram\Application\Services\TelegramEventPollIntentions;
use App\Modules\Telegram\Application\Services\TelegramEventPollTerms;
use Illuminate\Support\Facades\DB;

/**
 * Source-aware RSVP writer used by the background poll reconciliation job.
 * Existing responses without a current ownership record remain authoritative.
 */
final readonly class ApplyInitialTelegramPollParticipation
{
    public function __construct(
        private TelegramEventPollIntentions $intentions,
        private ContextualActionIntents $contextual,
        private EventIdentityParticipationService $participants,
        private SetEventParticipationHandler $rsvp,
    ) {}

    public function handle(int $eventId, int $canonicalUserId): string
    {
        return DB::transaction(function () use ($eventId, $canonicalUserId): string {
            // Same lock order as SocialActionLimiter / SetEventParticipationHandler.
            $user = User::query()->lockForUpdate()->find($canonicalUserId);
            if ($user === null || $user->canonical_user_id !== null
                || ! $this->contextual->ready($user)) {
                return 'identity_not_ready';
            }

            $event = Event::query()->lockForUpdate()->find($eventId);
            if ($event === null || ! $this->eligible($event)) {
                return 'event_requires_portal';
            }

            if ($event->organizerActor()->whereIn('user_id', $user->identityIds())->exists()) {
                return 'existing_response';
            }

            $rows = $event->participants()->whereIn('user_id', $user->identityIds())->lockForUpdate()->get();
            if ($rows->count() > 1 || ($rows->isNotEmpty() && (int) $rows->first()->user_id !== $canonicalUserId)) {
                return 'existing_response';
            }
            $participant = $rows->first();
            $termsHash = TelegramEventPollTerms::hash($event);
            $ownership = $participant === null ? null : DB::table('event_participant_rsvp_sources')
                ->where('participant_id', $participant->id)->first();
            if ($participant !== null && ($ownership === null || $ownership->source !== 'telegram_poll'
                || (int) $ownership->confirmation_version !== (int) $event->participation_confirmation_version
                || $ownership->terms_hash !== $termsHash
                || $participant->confirmation_version !== $event->participation_confirmation_version)) {
                return 'existing_response';
            }

            // Re-read after locking the user and event. Do not trust a stale
            // option from an inbound queue payload or a caller-supplied status.
            $projection = $this->intentions->forEvent($eventId, $termsHash);
            if (in_array($canonicalUserId, $projection['conflicts'], true)) {
                return 'conflict';
            }
            $option = $projection['intents'][$canonicalUserId] ?? null;
            $evidence = $projection['evidence'][$canonicalUserId] ?? [];
            if ($option === null) {
                // Missing/closed/invalid polls are not retractions. Require
                // explicit empty choices for every previously applied vote.
                $previous = $ownership === null ? [] : json_decode($ownership->vote_ids, true, flags: JSON_THROW_ON_ERROR);
                $retracted = $projection['retracted'][$canonicalUserId] ?? [];
                if ($previous === [] || array_diff($previous, $retracted) !== []) {
                    return 'no_intention';
                }
                $status = EventParticipantStatusEnum::LEFT;
                $evidence = $previous;
            } else {
                $status = match ($option) {
                    0 => EventParticipantStatusEnum::CONFIRMED,
                    1 => EventParticipantStatusEnum::LEFT,
                    2 => EventParticipantStatusEnum::TENTATIVE,
                };
            }

            if ($participant !== null && $participant->status === $status) {
                // Do not invoke the portal reaffirmation branch or consume quota.
                DB::table('event_participant_rsvp_sources')->where('participant_id', $participant->id)
                    ->update(['vote_ids' => json_encode($evidence, JSON_THROW_ON_ERROR)]);

                return 'unchanged';
            }

            // Use the ordinary RSVP writer, including its limit, timeline,
            // verified contact and reconfirmation rules. Exceptions remain
            // visible to the caller; never mark a rejected vote as applied.
            $this->rsvp->handle($event->routeIdentifier(), $user, $status,
                contextual: true, deferEventChanged: true);

            $participant = $this->participants->effectiveParticipant($event, $user);
            if ($participant === null || (int) $participant->user_id !== $canonicalUserId) {
                throw new \LogicException('Poll RSVP did not produce the expected canonical participant.');
            }
            DB::table('event_participant_rsvp_sources')->updateOrInsert(['participant_id' => $participant->id], [
                'source' => 'telegram_poll',
                'confirmation_version' => $event->participation_confirmation_version,
                'terms_hash' => $termsHash,
                'vote_ids' => json_encode($evidence, JSON_THROW_ON_ERROR),
                'applied_at' => now(),
            ]);

            return 'applied';
        }, 3);
    }

    public function eligible(Event $event): bool
    {
        return ! $event->trashed()
            && ($event->getAttributes()['closed_at'] ?? null) === null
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
        // #1332 introduces this model together with the planned_event_id schema.
        // Keep the MVP independently testable before that PR is integrated.
        // Remove the existence check when the centralized integration is complete.
        return class_exists(\App\Modules\VenueBooking\Domain\Models\VenueExternalRentalClaim::class)
            && \App\Modules\VenueBooking\Domain\Models\VenueExternalRentalClaim::query()
                ->where('planned_event_id', $event->id)
                ->where('status', 'pending')->exists();
    }
}
