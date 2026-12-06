<?php

namespace App\Modules\Venue\Application\UseCases;

use App\Modules\Contract\Application\Services\ContractRevisionService;
use App\Modules\Contract\Domain\Enums\ContractFamilyEnum;
use App\Modules\Contract\Domain\Enums\ContractMembershipScopeTypeEnum;
use App\Modules\Contract\Domain\Enums\ContractStatusEnum;
use App\Modules\Contract\Domain\Enums\VenueMembershipAccessLevelEnum;
use App\Modules\Contract\Domain\Models\Contract;
use App\Modules\Contract\Domain\Models\ContractMembership;
use App\Modules\Identity\Domain\Enums\UserParticipationRoleAssignerEnum;
use App\Modules\Identity\Domain\Enums\UserSystemRoleEnum;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Venue\Application\Services\VenueCommercialAccess;
use App\Modules\Venue\Domain\Enums\VenuePermissionEnum;
use App\Modules\Venue\Domain\Events\VenueMembershipGranted;
use App\Modules\Venue\Domain\Events\VenueMembershipRevoked;
use App\Modules\Venue\Domain\Exceptions\VenueMembershipException;
use App\Modules\Venue\Domain\Models\Venue;
use App\Modules\Venue\Domain\Models\VenueCourt;
use App\Support\Features\FeatureFlags;
use App\Support\Features\VenueRentalFeature;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

final readonly class ManageVenueMembershipHandler
{
    public function __construct(
        private VenueCommercialAccess $access,
        private FeatureFlags $features,
    ) {}

    /** @param array<VenuePermissionEnum>|null $permissions */
    public function grant(
        Venue $venue,
        User $target,
        VenueMembershipAccessLevelEnum $role,
        User $issuer,
        ?array $permissions = null,
        ?VenueCourt $court = null,
    ): ContractMembership {
        $this->features->ensureEnabled(VenueRentalFeature::RENTAL_FLOW);
        $target = $target->canonical();
        $issuer = $issuer->canonical();

        if (! $target->isConfirmed() || $target->isBlocked() || $target->trashed()) {
            throw new VenueMembershipException('Коммерческую роль можно выдать только подтверждённому активному пользователю.');
        }

        if (! $role->isCommercialRole() || $role === VenueMembershipAccessLevelEnum::OWNER) {
            throw new VenueMembershipException('Роль владельца выдаётся только через подтверждение владения.');
        }

        return DB::transaction(function () use ($venue, $target, $role, $issuer, $permissions, $court): ContractMembership {
            $venue = Venue::query()->lockForUpdate()->findOrFail($venue->id);
            $this->assertCourtBelongsToVenue($court, $venue);
            $this->authorize($issuer, $venue, $court);
            $this->assertEditorialDelegation($issuer, $venue, $court, $this->permissionValues($role, $permissions));

            if ($this->activeMemberships($venue, $court)
                ->whereIn('user_id', $target->identityIds())
                ->where('access_level', $role->value)
                ->exists()) {
                throw new VenueMembershipException('У пользователя уже есть эта активная роль на площадке.');
            }

            $contract = Contract::query()->create([
                'family' => ContractFamilyEnum::MEMBERSHIP,
                'name' => "{$role->label()}: {$venue->name}".($court ? " / {$court->name}" : ''),
                'status' => ContractStatusEnum::ACTIVE,
                'starts_at' => now(),
                'assigned_by' => $issuer->id,
                'assigned_at' => now(),
                'assigner' => UserParticipationRoleAssignerEnum::USER,
                'comment' => $this->overrideComment($issuer),
            ]);

            $membership = $contract->membership()->create([
                'scope_type' => $court === null
                    ? ContractMembershipScopeTypeEnum::VENUE
                    : ContractMembershipScopeTypeEnum::VENUE_COURT,
                'scope_id' => $court?->id ?? $venue->id,
                'user_id' => $target->id,
                'access_level' => $role->value,
            ]);

            $this->replacePermissions($contract, $role, $permissions);
            DB::afterCommit(static fn () => event(new VenueMembershipGranted($membership->id)));

            return $membership->load('contract.permissions');
        });
    }

    /** @param array<VenuePermissionEnum>|null $permissions */
    public function change(
        Venue $venue,
        ContractMembership $membership,
        VenueMembershipAccessLevelEnum $role,
        User $issuer,
        ?array $permissions = null,
        string $reason = 'Изменение коммерческой роли и полномочий площадки',
    ): ContractMembership {
        $this->features->ensureEnabled(VenueRentalFeature::RENTAL_FLOW);
        $issuer = $issuer->canonical();

        if (! $role->isCommercialRole() || $role === VenueMembershipAccessLevelEnum::OWNER) {
            throw new VenueMembershipException('Роль владельца изменяется только через отдельный процесс передачи владения.');
        }

        return DB::transaction(function () use ($venue, $membership, $role, $issuer, $permissions, $reason): ContractMembership {
            $venue = Venue::query()->lockForUpdate()->findOrFail($venue->id);
            $membership = ContractMembership::query()->with('contract')->lockForUpdate()->findOrFail($membership->id);
            $court = $this->courtFromMembership($membership, $venue);
            $this->authorize($issuer, $venue, $court);
            if ($membership->contract?->comment === \App\Modules\Venue\Domain\Models\VenueAgentAgreement::CONTRACT_MARKER) {
                throw new VenueMembershipException('Агентский договор изменяется только через отдельный процесс согласования.');
            }

            if (in_array($membership->access_level, [VenueMembershipAccessLevelEnum::OWNER->value, 'primary_manager'], true)) {
                throw new VenueMembershipException('Владелец и основной управляющий изменяются только отдельным процессом передачи полномочий.');
            }

            if ($this->activeMemberships($venue, $court)
                ->where('id', '!=', $membership->id)
                ->where('user_id', $membership->user_id)
                ->where('access_level', $role->value)
                ->exists()) {
                throw new VenueMembershipException('У пользователя уже есть эта активная роль на площадке.');
            }

            $revisions = app(ContractRevisionService::class);
            $contract = $revisions->lockContract((int) $membership->contract_id);
            if ($contract->status !== ContractStatusEnum::ACTIVE
                || ($contract->expires_at !== null && $contract->expires_at->lessThanOrEqualTo(now()))) {
                throw new VenueMembershipException('Договор больше не действует.');
            }
            $values = $this->permissionValues($role, $permissions);
            $this->assertEditorialDelegation($issuer, $venue, $court,
                array_diff($values, $contract->permissions->pluck('permission')->all()));
            $revisions->change($contract, [
                'role' => $role->value,
                'permissions' => $values,
            ], $issuer, $reason, 'venue');

            return $membership->refresh()->load('contract.permissions', 'contract.pendingRevision');
        });
    }

    public function revoke(Venue $venue, ContractMembership $membership, User $issuer): ContractMembership
    {
        $this->features->ensureEnabled(VenueRentalFeature::RENTAL_FLOW);
        $issuer = $issuer->canonical();

        return DB::transaction(function () use ($venue, $membership, $issuer): ContractMembership {
            $venue = Venue::query()->lockForUpdate()->findOrFail($venue->id);
            $membership = ContractMembership::query()->with('contract')->lockForUpdate()->findOrFail($membership->id);
            $court = $this->courtFromMembership($membership, $venue);
            $this->authorize($issuer, $venue, $court);
            if ($membership->contract?->comment === \App\Modules\Venue\Domain\Models\VenueAgentAgreement::CONTRACT_MARKER) {
                throw new VenueMembershipException('Агентский договор отзывается только через отдельный процесс.');
            }

            if (in_array($membership->access_level, [VenueMembershipAccessLevelEnum::OWNER->value, 'primary_manager'], true)) {
                throw new VenueMembershipException('Нельзя отозвать владельца или основного управляющего без передачи полномочий.');
            }

            $contract = app(ContractRevisionService::class)->lockContract((int) $membership->contract_id);
            app(ContractRevisionService::class)->cancelPending($contract);
            $contract->forceFill([
                'status' => ContractStatusEnum::INACTIVE,
                'expires_at' => now(),
                'comment' => trim(implode(' ', array_filter([
                    $membership->contract->comment,
                    "Отозвано пользователем #{$issuer->id}.",
                    $this->overrideComment($issuer),
                ]))),
            ])->save();
            DB::afterCommit(static fn () => event(new VenueMembershipRevoked($membership->id)));

            return $membership->refresh()->load('contract.permissions');
        });
    }

    private function assertEditorialDelegation(User $issuer, Venue $venue, ?VenueCourt $court, array $values): void
    {
        foreach ([VenuePermissionEnum::EDIT, VenuePermissionEnum::EDIT_BANNER] as $permission) {
            if (! in_array($permission->value, $values, true)) continue;
            if ($court !== null && $permission === VenuePermissionEnum::EDIT_BANNER) {
                throw new VenueMembershipException('Баннер принадлежит площадке, а не залу.');
            }
            $allowed = $court === null
                ? $this->access->allows($issuer, $venue, $permission)
                : $this->access->allowsForCourt($issuer, $court, $permission);
            if (! $allowed) {
                throw new VenueMembershipException('Нельзя делегировать отсутствующее у вас право редактирования.');
            }
        }
    }

    private function authorize(User $issuer, Venue $venue, ?VenueCourt $court = null): void
    {
        $allowed = $court === null
            ? $this->access->allows($issuer, $venue, VenuePermissionEnum::MANAGE_MEMBERSHIPS)
            : $this->access->allowsForCourt($issuer, $court, VenuePermissionEnum::MANAGE_MEMBERSHIPS);
        if (! $allowed) {
            throw new VenueMembershipException('Недостаточно прав для управления коммерческими ролями площадки.');
        }
    }

    private function activeMemberships(Venue $venue, ?VenueCourt $court = null): Builder
    {
        $now = now();

        return ContractMembership::query()
            ->where('scope_type', ($court === null
                ? ContractMembershipScopeTypeEnum::VENUE
                : ContractMembershipScopeTypeEnum::VENUE_COURT)->value)
            ->where('scope_id', $court?->id ?? $venue->id)
            ->whereHas('contract', fn (Builder $query) => $query
                ->where('status', ContractStatusEnum::ACTIVE->value)
                ->where(fn (Builder $query) => $query->whereNull('starts_at')->orWhere('starts_at', '<=', $now))
                ->where(fn (Builder $query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', $now)));
    }

    /** @param array<VenuePermissionEnum>|null $permissions */
    private function replacePermissions(
        Contract $contract,
        VenueMembershipAccessLevelEnum $role,
        ?array $permissions,
    ): void {
        $values = $this->permissionValues($role, $permissions);
        $contract->permissions()->delete();
        $contract->permissions()->createMany(array_map(
            static fn (string $permission): array => ['permission' => $permission],
            $values,
        ));
    }

    /** @param array<VenuePermissionEnum>|null $permissions */
    private function permissionValues(VenueMembershipAccessLevelEnum $role, ?array $permissions): array
    {
        $permissions ??= $role->defaultPermissions();
        $allowed = array_map(static fn (VenuePermissionEnum $permission): string => $permission->value, $role->allowedPermissions());
        $values = array_values(array_unique(array_map(
            static fn (VenuePermissionEnum $permission): string => $permission->value,
            $permissions,
        )));

        if (array_diff($values, $allowed) !== []) {
            throw new VenueMembershipException('Выбранные права не соответствуют коммерческой роли.');
        }

        return $values;
    }

    private function assertCourtBelongsToVenue(?VenueCourt $court, Venue $venue): void
    {
        if ($court !== null && ($court->venue_id !== $venue->id || $court->trashed())) {
            throw new VenueMembershipException('Зал не относится к выбранной площадке.');
        }
    }

    private function courtFromMembership(ContractMembership $membership, Venue $venue): ?VenueCourt
    {
        if ($membership->scope_type === ContractMembershipScopeTypeEnum::VENUE
            && $membership->scope_id === $venue->id) {
            return null;
        }
        if ($membership->scope_type === ContractMembershipScopeTypeEnum::VENUE_COURT) {
            $court = VenueCourt::query()->where('venue_id', $venue->id)
                ->find($membership->scope_id);
            if ($court !== null) {
                return $court;
            }
        }

        throw new VenueMembershipException('Роль не относится к выбранной площадке или её залам.');
    }

    private function overrideComment(User $issuer): ?string
    {
        return $issuer->hasSystemRole(UserSystemRoleEnum::SUPERADMIN)
            ? "Emergency superadmin override by user #{$issuer->id}."
            : null;
    }
}
