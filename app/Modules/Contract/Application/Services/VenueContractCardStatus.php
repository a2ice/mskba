<?php

namespace App\Modules\Contract\Application\Services;

use App\Modules\Venue\Domain\Enums\VenueOwnershipClaimStatusEnum;

enum VenueContractCardStatus: string
{
    case DRAFT = 'draft';
    case PENDING = 'pending';
    case REJECTED = 'rejected';
    case CANCELLED = 'cancelled';
    case BLOCKED = 'blocked';
    case ACTIVE = 'active';
    case INACTIVE = 'inactive';
    case AWAITING = 'awaiting';
    case UNCONFIRMED = 'unconfirmed';

    public function label(): string
    {
        return match ($this) {
            self::DRAFT => 'Черновик',
            self::PENDING => 'Заявка на рассмотрении',
            self::REJECTED => 'Заявка отклонена',
            self::CANCELLED => 'Заявка отменена',
            self::BLOCKED => 'Заблокировано',
            self::ACTIVE => 'Контракт действует',
            self::INACTIVE => 'Контракт прекращён',
            self::AWAITING => 'Контракт пока не действует',
            self::UNCONFIRMED => 'Требуется подтверждение',
        };
    }

    public function tone(): string
    {
        return match ($this) {
            self::ACTIVE => 'active',
            self::DRAFT => 'neutral',
            self::REJECTED, self::CANCELLED, self::BLOCKED, self::INACTIVE => 'danger',
            default => 'warning',
        };
    }

    /** Presentation only. Never grants contract or venue permissions. */
    public static function resolve(array $contracts, ?VenueOwnershipClaimStatusEnum $claim, bool $restricted): self
    {
        // An ownership-claim restriction does not revoke a separate effective contract.
        if (collect($contracts)->contains(fn (array $contract): bool => $contract['effective'])) {
            return self::ACTIVE;
        }

        if ($restricted) {
            return self::BLOCKED;
        }

        $claimStatus = match ($claim) {
            VenueOwnershipClaimStatusEnum::DRAFT => self::DRAFT,
            VenueOwnershipClaimStatusEnum::PENDING => self::PENDING,
            VenueOwnershipClaimStatusEnum::REJECTED => self::REJECTED,
            VenueOwnershipClaimStatusEnum::CANCELLED => self::CANCELLED,
            VenueOwnershipClaimStatusEnum::BLOCKED => self::BLOCKED,
            default => null,
        };

        if ($claimStatus !== null) {
            return $claimStatus;
        }

        if ($contracts === []) {
            return self::UNCONFIRMED;
        }

        return collect($contracts)->every(fn (array $contract): bool => $contract['terminated'])
            ? self::INACTIVE
            : self::AWAITING;
    }
}
