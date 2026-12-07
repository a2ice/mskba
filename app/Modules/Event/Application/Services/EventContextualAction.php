<?php

namespace App\Modules\Event\Application\Services;

use App\Modules\Event\Application\UseCases\SetEventParticipationHandler;
use App\Modules\Event\Domain\Enums\EventParticipantStatusEnum;
use App\Modules\Event\Domain\Enums\EventStatusEnum;
use App\Modules\Event\Domain\Enums\EventVisibilityEnum;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Identity\Domain\Models\ContextualActionIntent;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Social\Application\Services\SocialWallService;

final class EventContextualAction
{
    public const RSVP = 'event_rsvp';
    public const QUESTION = 'event_question';

    public function target(string $identifier, string $kind): Event
    {
        $event = Event::query()->whereRouteIdentifier($identifier)->firstOrFail();
        $this->assertEligible($event, $kind);
        return $event;
    }

    private function assertEligible(Event $event, string $kind): void
    {
        abort_unless(in_array($kind, [self::RSVP, self::QUESTION], true)
            && $event->visibility === EventVisibilityEnum::PUBLIC
            && $event->status === EventStatusEnum::PUBLISHED && ! $event->hasEnded()
            && ($kind !== self::QUESTION || ($event->discussion_enabled ?? true)), 404);
    }

    public function execute(ContextualActionIntent $intent, User $user): void
    {
        $event = Event::query()->findOrFail($intent->target_id);
        $this->assertEligible($event, $intent->kind);
        // The domain writer revalidates the event under its own row lock.
        if ($intent->kind === self::RSVP) {
            app(SetEventParticipationHandler::class)->handle($event->routeIdentifier(), $user,
                EventParticipantStatusEnum::from($intent->payload['status']), contextual: true);
        } else {
            app(SocialWallService::class)->postEventQuestion($event, $user, $intent->payload['body'], $intent->public_id);
        }
    }

    public function event(ContextualActionIntent $intent): Event
    {
        abort_unless(in_array($intent->kind, [self::RSVP, self::QUESTION], true), 404);
        return Event::query()->findOrFail($intent->target_id);
    }
}
