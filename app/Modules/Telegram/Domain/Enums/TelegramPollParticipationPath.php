<?php

namespace App\Modules\Telegram\Domain\Enums;

enum TelegramPollParticipationPath: string
{
    case EVENT_RSVP = 'event_rsvp';
    case INDIVIDUAL_APPLICATION = 'individual_application';
    case COST_CONFIRMATION = 'cost_confirmation';
    case TEAM_PORTAL = 'team_portal';
    case PORTAL_ONLY = 'portal_only';
    case UNAVAILABLE = 'unavailable';
}
