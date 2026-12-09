<?php

namespace App\Modules\Telegram\Application\Services;

use App\Modules\Event\Domain\Enums\EventStatusEnum;
use App\Modules\Event\Domain\Enums\EventTypeEnum;
use App\Modules\Event\Domain\Enums\EventVisibilityEnum;
use App\Modules\Event\Domain\Enums\GameRecruitmentModeEnum;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Telegram\Domain\Enums\TelegramPollParticipationPath as Path;

/**
 * Read-only event-level routing policy. This is not authorization, price
 * acceptance, an admission decision or a participant mutation.
 * Future writers must re-evaluate under their domain transaction locks.
 */
final class TelegramPollParticipationPolicy
{
    public function forEvent(Event $event): Path
    {
        if ($event->trashed() || $event->visibility !== EventVisibilityEnum::PUBLIC
            || $event->status !== EventStatusEnum::PUBLISHED || $event->starts_at === null
            || ! $event->starts_at->isFuture() || $event->ends_at === null
            || ! $event->ends_at->greaterThan($event->starts_at)) {
            return Path::UNAVAILABLE;
        }

        // A primary game in an event-first container does not own the
        // event-wide participant pool. Only standalone games use admissions.
        $primary = $event->primary_game_id === null ? null : $event->primaryGame()->first();
        if ($event->primary_game_id !== null && ($primary === null || (int) $primary->event_id !== (int) $event->id)) {
            return Path::PORTAL_ONLY;
        }
        $standalone = $primary !== null && ! $primary->uses_event_planning;

        if ($standalone && $primary->recruitment_mode === GameRecruitmentModeEnum::PREFORMED_TEAMS) {
            // A personal vote never selects a team or grants its representative permissions.
            return Path::TEAM_PORTAL;
        }

        if ($event->is_paid || (int) $event->total_cost_minor !== 0 || (int) $event->participant_cost_minor !== 0) {
            // A vote is not acceptance of current cost terms or payment.
            return Path::COST_CONFIRMATION;
        }

        if ($event->time_confirmed !== true || $event->booking_id !== null || $event->booking()->exists()) {
            return Path::PORTAL_ONLY;
        }

        if ($standalone) {
            return $event->type === EventTypeEnum::GAME
                && $primary->recruitment_mode === GameRecruitmentModeEnum::INDIVIDUAL_DRAFT
                && $primary->acceptsAdmissions() && $primary->actual_ended_at === null
                    ? Path::INDIVIDUAL_APPLICATION
                    : Path::PORTAL_ONLY;
        }

        // Unexpected standalone child games must not be interpreted as
        // ordinary event-first planning. Do not select any game implicitly.
        if ($event->games()->where(function ($query): void {
            $query->where('uses_event_planning', false)->orWhereNull('uses_event_planning');
        })->exists()) {
            return Path::PORTAL_ONLY;
        }

        return in_array($event->type, [EventTypeEnum::GAME, EventTypeEnum::TRAINING, EventTypeEnum::GAME_TRAINING], true)
            ? Path::EVENT_RSVP
            : Path::PORTAL_ONLY;
    }
}
