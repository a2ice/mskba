<?php

namespace App\Modules\Venue\Application\Services;

use App\Modules\Identity\Application\Services\BackofficePermissionManager;
use App\Modules\Identity\Domain\Enums\UserOperationalPermissionEnum as Permission;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Venue\Domain\Models\Venue;

/** Backoffice-only authorization; never a fallback for account routes. */
final readonly class BackofficeScheduleAccess
{
    public function __construct(private BackofficePermissionManager $permissions) {}

    public function allows(User $user, Venue $venue): bool
    {
        $user = $user->canonical();

        return $user->isConfirmed() && ! $user->isBlocked() && ! $user->trashed() && ! $user->isAnonymized()
            && $venue->allowsOperationalChanges()
            && $this->permissions->allows($user, Permission::BACKOFFICE_ACCESS)
            && $this->permissions->allows($user, Permission::BACKOFFICE_VENUE_MANAGE);
    }
}
