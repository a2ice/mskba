<?php

namespace App\Modules\Event\Domain\Enums;

enum EventParticipationInvoiceStatusEnum: string
{
    case ISSUED = 'issued';
    case PAID = 'paid';
    case VOID = 'void';

    public function label(): string
    {
        return match ($this) {
            self::ISSUED => 'Ожидает оплаты',
            self::PAID => 'Оплачен',
            self::VOID => 'Аннулирован',
        };
    }
}
