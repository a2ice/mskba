<?php
namespace App\Modules\Invitation\Domain\Enums;
enum InvitationCategoryEnum: string
{
    case ADMINISTRATIVE = 'administrative';
    case USER = 'user';
}
