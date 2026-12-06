<?php

namespace App\Modules\Venue\Application\Services;

use App\Modules\Contract\Application\Services\EntityContractManager;
use App\Modules\Contract\Domain\Enums\ContractMembershipScopeTypeEnum;
use App\Modules\Identity\Domain\Enums\UserSystemRoleEnum;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Venue\Domain\Enums\VenuePermissionEnum;
use App\Modules\Venue\Domain\Models\Venue;

/**
 * Account editor capabilities combine contract scope, independent global editorial
 * grants and legacy bootstrap. Filament access alone is never an editor grant.
 */
final readonly class AccountVenueEditorAccess
{
    public function __construct(
        private VenueMembershipAccess $memberships,
        private VenueAccessResolver $venues,
        private EntityContractManager $contracts,
    ) {}

    /** @return array<string, bool> */
    public function capabilities(?User $user, Venue $venue): array
    {
        $empty = array_fill_keys([
            'general', 'address', 'facilities', 'photos', 'banner', 'courts',
            'schedule', 'contracts', 'rental', 'offers', 'memberships', 'special_terms',
        ], false);

        if ($user === null || $user->isBlocked() || $user->trashed() || $venue->trashed()) {
            return $empty;
        }

        $user = $user->canonical();
        if ($user->isBlocked() || $user->trashed() || $user->isAnonymized()) {
            return $empty;
        }
        $global = app(VenueGlobalEditorialAccess::class);
        // The ownerless bootstrap phase retains the post-create workflow.
        $bootstrap = in_array($venue->id, $this->venues->bootstrapOwnedVenueIdsFor($user), true);
        $editContract = $this->memberships->allows($user, $venue, VenuePermissionEnum::EDIT);
        $details = $venue->allowsDetailsEditing() && ($editContract || $bootstrap || $global->details($user, $venue));
        $schedule = $venue->allowsOperationalChanges() && (
            $this->memberships->allows($user, $venue, VenuePermissionEnum::EDIT_SCHEDULE) || $bootstrap
        );
        $managed = fn (VenuePermissionEnum $permission): bool =>
            $this->memberships->allows($user, $venue, $permission);

        return [
            'general' => $details,
            'address' => $details,
            'facilities' => $details,
            'photos' => $details && ! $venue->hasPendingModerationRequest(),
            'banner' => ! $venue->hasPendingModerationRequest() && $this->hasBannerGrant($user, $venue, $bootstrap),
            'courts' => $venue->allowsDetailsEditing() && ($editContract || $bootstrap),
            'schedule' => $schedule,
            'contracts' => $this->contracts->allows(
                $user, ContractMembershipScopeTypeEnum::VENUE, $venue->id,
                VenuePermissionEnum::MANAGE_CONTRACTS->value,
            ),
            'special_terms' => app(\App\Modules\VenueBooking\Application\Services\VenueSpecialTermsManager::class)->canManage($user, $venue),
            'rental' => $managed(VenuePermissionEnum::MANAGE_BOOKING_POLICY),
            'offers' => $managed(VenuePermissionEnum::MANAGE_GROUP_OFFERS),
            'memberships' => $managed(VenuePermissionEnum::MANAGE_MEMBERSHIPS),
        ];
    }

    /** Read-only confirmation while the banner mutation capability is locked. */
    public function canViewPendingBanner(?User $user, Venue $venue): bool
    {
        if ($user === null || $user->isBlocked() || $user->trashed() || $venue->trashed()
            || ! $venue->hasPendingModerationRequest()) {
            return false;
        }

        $user = $user->canonical();
        if ($user->isBlocked() || $user->trashed() || $user->isAnonymized()) {
            return false;
        }

        return $this->hasBannerGrant($user, $venue, in_array($venue->id, $this->venues->bootstrapOwnedVenueIdsFor($user), true));
    }

    private function hasBannerGrant(User $user, Venue $venue, bool $bootstrap): bool
    {
        return $venue->allowsDetailsEditing() && ($this->memberships->allows($user, $venue, VenuePermissionEnum::EDIT_BANNER)
            || $bootstrap || app(VenueGlobalEditorialAccess::class)->banner($user, $venue));
    }

    public function canOpen(?User $user, Venue $venue): bool
    {
        return in_array(true, $this->capabilities($user, $venue), true);
    }
}
