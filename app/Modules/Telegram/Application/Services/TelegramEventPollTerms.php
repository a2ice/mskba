<?php

namespace App\Modules\Telegram\Application\Services;

use App\Modules\Event\Domain\Models\Event;

/** Stable snapshot of the event conditions under which a native poll was sent. */
final class TelegramEventPollTerms
{
    public static function hash(Event $event): string
    {
        return hash('sha256', json_encode([
            'event_id' => (int) $event->id,
            'confirmation_version' => (int) $event->participation_confirmation_version,
            'type' => $event->type->value,
            'venue_id' => $event->venue_id === null ? null : (int) $event->venue_id,
            'court_id' => $event->venue_court_id === null ? null : (int) $event->venue_court_id,
            'starts_at' => $event->starts_at?->getTimestamp(),
            'ends_at' => $event->ends_at?->getTimestamp(),
            'time_confirmed' => (bool) $event->time_confirmed,
            'is_paid' => (bool) $event->is_paid,
            'total_cost_minor' => $event->total_cost_minor,
            'participant_cost_minor' => $event->participant_cost_minor,
            'booking_id' => $event->booking_id,
            'primary_game_id' => $event->primary_game_id,
            'cost_comment' => $event->cost_comment,
            'time_comment' => $event->time_comment,
        ], JSON_THROW_ON_ERROR));
    }
}
