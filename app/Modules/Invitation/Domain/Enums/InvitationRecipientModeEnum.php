<?php
namespace App\Modules\Invitation\Domain\Enums;
enum InvitationRecipientModeEnum: string
{
    case CANONICAL_USER = 'canonical_user';
    case FIXED_CONTACT = 'fixed_contact';
    case OPEN_LINK = 'open_link';
}
