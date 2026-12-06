<?php

namespace App\Modules\Venue\Application\Services;

use App\Modules\Identity\Application\Services\UserOperationalPermissionChecker;
use App\Modules\Identity\Domain\Enums\UserOperationalPermissionEnum as Permission;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Venue\Domain\Models\Venue;

/** Global editorial rights, deliberately not a contract/booking/Filament ACL. */
final readonly class VenueGlobalEditorialAccess
{
    public function __construct(private UserOperationalPermissionChecker $permissions) {}

    public function details(?User $user, Venue $venue): bool
    {
        return $this->allows($user, $venue, Permission::EDIT_VENUES);
    }

    public function banner(?User $user, Venue $venue): bool
    {
        return $this->allows($user, $venue, Permission::EDIT_VENUE_BANNERS);
    }

    private function allows(?User $user, Venue $venue, Permission $permission): bool
    {
        $user = $user?->canonical();

        return $user !== null && $user->isConfirmed() && ! $user->isBlocked()
            && ! $user->trashed() && ! $user->isAnonymized() && ! $venue->trashed()
            && $venue->allowsDetailsEditing()
            && $this->permissions->allows($user, $permission);
    }
}
