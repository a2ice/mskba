<?php

namespace App\Modules\Contract\Domain\Enums;

use App\Modules\Venue\Domain\Enums\VenuePermissionEnum;

enum VenueMembershipAccessLevelEnum: string
{
    case OWNER = 'owner';
    case ADMIN = 'admin';
    case MANAGER = 'manager';
    case STAFF = 'staff';
    case AGENT = 'agent';
    case BOOKING_OPERATOR = 'booking_operator';
    case FINANCE_VIEWER = 'finance_viewer';

    public function label(): string
    {
        return match ($this) {
            self::OWNER => 'Владелец',
            self::ADMIN => 'Администратор',
            self::MANAGER => 'Менеджер',
            self::STAFF => 'Сотрудник',
            self::AGENT => 'Агент',
            self::BOOKING_OPERATOR => 'Оператор бронирований',
            self::FINANCE_VIEWER => 'Финансовый наблюдатель',
        };
    }

    /**
     * @return array<VenuePermissionEnum>
     */
    public function defaultPermissions(): array
    {
        return match ($this) {
            self::OWNER => VenuePermissionEnum::cases(),
            self::ADMIN => [
                VenuePermissionEnum::MANAGE_GROUP_OFFERS,
                VenuePermissionEnum::VIEW,
                VenuePermissionEnum::EDIT,
                VenuePermissionEnum::EDIT_SCHEDULE,
            ],
            self::MANAGER => [
                VenuePermissionEnum::VIEW_EVENT_INTERESTS,
                VenuePermissionEnum::PROPOSE_EVENT_BOOKING,
                VenuePermissionEnum::VIEW,
                VenuePermissionEnum::EDIT_SCHEDULE,
                VenuePermissionEnum::MANAGE_BOOKING_POLICY,
                VenuePermissionEnum::VIEW_BOOKING_REQUESTS,
                VenuePermissionEnum::CONFIRM_BOOKING_REQUESTS,
                VenuePermissionEnum::REJECT_BOOKING_REQUESTS,
            ],
            self::STAFF => [
                VenuePermissionEnum::VIEW,
            ],
            self::AGENT => [
                VenuePermissionEnum::VIEW,
                VenuePermissionEnum::VIEW_EVENT_INTERESTS,
            ],
            self::BOOKING_OPERATOR => [
                VenuePermissionEnum::VIEW_EVENT_INTERESTS,
                VenuePermissionEnum::PROPOSE_EVENT_BOOKING,
                VenuePermissionEnum::VIEW,
                VenuePermissionEnum::VIEW_BOOKING_REQUESTS,
                VenuePermissionEnum::CONFIRM_BOOKING_REQUESTS,
                VenuePermissionEnum::REJECT_BOOKING_REQUESTS,
            ],
            self::FINANCE_VIEWER => [
                VenuePermissionEnum::VIEW,
                VenuePermissionEnum::VIEW_PAYMENTS,
            ],
        };
    }

    /** @return array<VenuePermissionEnum> */
    public function allowedPermissions(): array
    {
        return match ($this) {
            self::OWNER => VenuePermissionEnum::cases(),
            self::MANAGER => [
                ...$this->defaultPermissions(),
                VenuePermissionEnum::EDIT,
                VenuePermissionEnum::EDIT_BANNER,
                VenuePermissionEnum::MANAGE_SPECIAL_TERMS,
                VenuePermissionEnum::MANAGE_MEMBERSHIPS,
                VenuePermissionEnum::MANAGE_GROUP_OFFERS,
                VenuePermissionEnum::VIEW_PAYMENTS,
                VenuePermissionEnum::CONFIRM_PAYMENTS,
                VenuePermissionEnum::MANAGE_FUNDS,
            ],
            self::BOOKING_OPERATOR => $this->defaultPermissions(),
            self::FINANCE_VIEWER => [
                ...$this->defaultPermissions(),
                VenuePermissionEnum::CONFIRM_PAYMENTS,
            ],
            self::ADMIN => [...$this->defaultPermissions(), VenuePermissionEnum::EDIT_BANNER, VenuePermissionEnum::MANAGE_SPECIAL_TERMS],
            self::STAFF, self::AGENT => array_values(array_unique([
                ...$this->defaultPermissions(),
                ...($this === self::STAFF ? [VenuePermissionEnum::EDIT, VenuePermissionEnum::EDIT_BANNER] : []),
                VenuePermissionEnum::MANAGE_SPECIAL_TERMS,
                VenuePermissionEnum::VIEW_EVENT_INTERESTS,
                VenuePermissionEnum::PROPOSE_EVENT_BOOKING,
                VenuePermissionEnum::VIEW_BOOKING_REQUESTS,
            ], SORT_REGULAR)),
        };
    }

    public function isCommercialRole(): bool
    {
        return in_array($this, [
            self::OWNER,
            self::MANAGER,
            self::BOOKING_OPERATOR,
            self::FINANCE_VIEWER,
            self::STAFF,
            self::AGENT,
        ], true);
    }
}
