<?php

namespace App\Modules\Invitation\Domain\Enums;

enum InvitationDecisionStatusEnum: string
{
    case PENDING = 'pending';
    case ACCEPTED = 'accepted';
    case DECLINED = 'declined';
    case REVOKED = 'revoked';
    case EXPIRED = 'expired';

    public function label(): string
    {
        return match ($this) {
            self::PENDING => 'Ожидает ответа',
            self::ACCEPTED => 'Принято',
            self::DECLINED => 'Отклонено',
            self::REVOKED => 'Аннулировано',
            self::EXPIRED => 'Просрочено',
        };
    }
}
