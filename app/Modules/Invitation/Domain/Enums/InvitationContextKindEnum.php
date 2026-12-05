<?php
namespace App\Modules\Invitation\Domain\Enums;
enum InvitationContextKindEnum: string
{
    case PERSONAL = 'personal';
    case VENUE = 'venue';
    case VENUE_BOOKING = 'venue_booking';
    case EVENT = 'event';
    case TEAM = 'team';
    case SECTION = 'section';
}
