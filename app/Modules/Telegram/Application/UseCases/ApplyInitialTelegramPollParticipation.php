<?php

namespace App\Modules\Telegram\Application\UseCases;

use App\Modules\Event\Application\Services\EventIdentityParticipationService;
use App\Modules\Event\Application\UseCases\SetEventParticipationHandler;
use App\Modules\Event\Domain\Enums\EventParticipantStatusEnum;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Identity\Application\Services\ContextualActionIntents;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Telegram\Application\Services\TelegramEventPollIntentions;
use App\Modules\Telegram\Application\Services\TelegramEventPollTerms;
use App\Modules\Telegram\Application\Services\TelegramPollRsvpEligibility;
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
        private TelegramPollRsvpEligibility $eligibility,
    ) {}

    public function handle(int $eventId, int $canonicalUserId): string
    {
        return DB::transaction(function () use ($eventId, $canonicalUserId): string {
            // Same lock order as SocialActionLimiter / SetEventParticipationHandler.
            $user = User::query()->lockForUpdate()->find($canonicalUserId);
            if ($user === null || $user->canonical_user_id !== null || $user->isIdentityAuthenticationRevoked()) {
                return 'identity_not_ready';
            }
            $provisional = $this->eligibility->provisional($user);
            if (! $this->contextual->ready($user) && ! $provisional) {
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
            // Serialize against receipts so the chosen option remains current until commit.
            \App\Modules\Telegram\Domain\Models\TelegramEventPoll::query()
                ->whereHas('publication', fn ($query) => $query->where('event_id', $eventId))
                ->orderBy('id')->lockForUpdate()->get(['id']);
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
            if ($provisional) {
                $this->rsvp->handleProvisionalTelegramPoll($event->routeIdentifier(), $user, $status);
            } else {
                $this->rsvp->handle($event->routeIdentifier(), $user, $status,
                    contextual: true, deferEventChanged: true);
            }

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
        return app(\App\Modules\Telegram\Application\Services\TelegramPollRsvpEligibility::class)->eligible($event);
    }
}
