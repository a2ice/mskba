<?php

namespace App\Modules\Invitation\Domain\Enums;

enum InvitationInteractionStatusEnum: string
{
    case CREATED = 'created';
    case SENT = 'sent';
    case VIEWED = 'viewed';
    case INTERESTED = 'interested';

    public function label(): string
    {
        return match ($this) {
            self::CREATED => 'Создано',
            self::SENT => 'Отправлено',
            self::VIEWED => 'Просмотрено',
            self::INTERESTED => 'Заинтересован',
        };
    }
}
