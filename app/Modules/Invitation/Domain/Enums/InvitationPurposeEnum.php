<?php
namespace App\Modules\Invitation\Domain\Enums;
enum InvitationPurposeEnum: string
{
    case VENUE_REPRESENTATION = 'venue_representation';
    case RENTAL_REQUEST = 'rental_request';
    case EVENT_PARTICIPATION = 'event_participation';
    case EVENT_ATTENDANCE = 'event_attendance';
    case GROUP_MEMBERSHIP = 'group_membership';
    case PERSONAL_CONNECTION = 'personal_connection';
}
