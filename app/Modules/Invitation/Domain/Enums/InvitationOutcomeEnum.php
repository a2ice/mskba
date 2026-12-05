<?php

namespace App\Modules\Invitation\Domain\Enums;

enum InvitationOutcomeEnum: string
{
    case AWAITING_RESPONSE = 'awaiting_response';
    case AWAITING_ACCOUNT = 'awaiting_account';
    case AWAITING_OWNERSHIP = 'awaiting_ownership';
    case AWAITING_AUTHORIZATION = 'awaiting_authorization';
    case PENDING = 'pending';
    case COMPLETED = 'completed';
    case DECLINED = 'declined';
    case REVOKED = 'revoked';
    case EXPIRED = 'expired';
}
