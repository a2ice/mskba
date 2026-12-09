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
use Illuminate\Support\Facades\DB;

/**
 * An explicitly invoked first-RSVP writer, not a queued reconciler yet.
 * Existing portal responses are authoritative until source ownership and
 * confirmation-version rules for subsequent changes have been implemented.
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

            if ($event->organizerActor()->whereIn('user_id', $user->identityIds())->exists()
                || $this->participants->effectiveParticipant($event, $user) !== null) {
                return 'existing_response';
            }

            // Re-read after locking the user and event. Do not trust a stale
            // option from an inbound queue payload or a caller-supplied status.
            $projection = $this->intentions->forEvent($eventId);
            if (in_array($canonicalUserId, $projection['conflicts'], true)) {
                return 'conflict';
            }
            $option = $projection['intents'][$canonicalUserId] ?? null;
            if ($option === null) {
                return 'no_intention';
            }

            $status = match ($option) {
                0 => EventParticipantStatusEnum::CONFIRMED,
                1 => EventParticipantStatusEnum::LEFT,
                2 => EventParticipantStatusEnum::TENTATIVE,
            };

            // Use the ordinary RSVP writer, including its limit, timeline,
            // verified contact and reconfirmation rules. Exceptions remain
            // visible to the caller; never mark a rejected vote as applied.
            $this->rsvp->handle($event->routeIdentifier(), $user, $status,
                contextual: true, deferEventChanged: true);

            return 'applied';
        }, 3);
    }

    private function eligible(Event $event): bool
    {
        return $event->visibility === EventVisibilityEnum::PUBLIC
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
            && $event->primary_game_id === null
            && ! $event->games()->exists();
    }
}
