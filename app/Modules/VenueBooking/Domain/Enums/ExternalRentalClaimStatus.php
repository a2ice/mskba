<?php

namespace App\Modules\VenueBooking\Domain\Enums;

enum ExternalRentalClaimStatus: string
{
    case PENDING = 'pending';
    case CONFIRMED = 'confirmed';
    case REJECTED = 'rejected';
    case BLOCKED = 'blocked';
    case CANCELLED = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::PENDING => 'На рассмотрении',
            self::CONFIRMED => 'Подтверждена',
            self::REJECTED => 'Отклонена',
            self::BLOCKED => 'Заблокирована',
            self::CANCELLED => 'Аренда отменена',
        };
    }
}
