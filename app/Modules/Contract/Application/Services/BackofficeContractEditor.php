<?php

namespace App\Modules\Contract\Application\Services;

use App\Modules\Contract\Domain\Enums\ContractMembershipScopeTypeEnum as Scope;
use App\Modules\Contract\Domain\Enums\ContractStatusEnum;
use App\Modules\Contract\Domain\Models\Contract;
use App\Modules\Event\Application\Services\EventContractResponsibilityService;
use App\Modules\SportsSection\Domain\Models\SportsSection;
use App\Modules\Identity\Application\Services\BackofficePermissionManager;
use App\Modules\Identity\Domain\Enums\UserOperationalPermissionEnum as Permission;
use App\Modules\Identity\Domain\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Administrative corrections are authorized by global backoffice rights.
 * Membership contracts never grant a Filament permission and never bypass
 * public consent or the separately verified commercial-venue workflow.
 */
final class BackofficeContractEditor
{
    public function canView(): bool
    {
        $user = auth('web')->user();
        $manager = app(BackofficePermissionManager::class);
        return $user !== null && $manager->allows($user, Permission::BACKOFFICE_ACCESS)
            && $manager->allows($user, Permission::BACKOFFICE_CONTRACT_VIEW);
    }

    public function canManage(): bool
    {
        $user = auth('web')->user();
        $manager = app(BackofficePermissionManager::class);
        return $user !== null && $manager->allows($user, Permission::BACKOFFICE_ACCESS)
            && $manager->allows($user, Permission::BACKOFFICE_CONTRACT_MANAGE);
    }

    public function canCreate(): bool
    {
        $user = auth('web')->user()?->canonical();

        return $this->canManage() && $user !== null && $user->isConfirmed()
            && ! $user->isBlocked() && ! $user->trashed()
            && $user->hasSystemRole(\App\Modules\Identity\Domain\Enums\UserSystemRoleEnum::SUPERADMIN);
    }

    /** @return array<string, string> */
    public function creationScopes(): array
    {
        $manager = app(EntityContractManager::class);

        return collect(Scope::cases())->filter(fn (Scope $scope): bool =>
            $scope->modelClass() !== null && $manager->allPermissions($scope) !== [])
            ->mapWithKeys(fn (Scope $scope): array => [$scope->value => $scope->label()])->all();
    }

    /** @return array<string, string> */
    public function scopePermissionOptions(?Scope $scope): array
    {
        if ($scope === null) return [];

        return collect(app(EntityContractManager::class)->permissionCatalog($scope))
            ->mapWithKeys(static fn (\BackedEnum $p): array => [$p->value => $p->label()])->all();
    }

    public function create(array $input): Contract
    {
        abort_unless($this->canCreate(), 403);
        $data = Validator::make($input, [
            'scope_type' => ['required', Rule::in(array_keys($this->creationScopes()))],
            'scope_id' => ['required', 'integer', 'min:1'],
            'user_id' => ['required', 'integer', 'min:1'],
            'name' => ['required', 'string', 'min:2', 'max:150'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'expires_at' => ['nullable', 'date', 'after:now'],
            'permissions' => ['required', 'array', 'min:1'],
            'permissions.*' => ['required', 'string', 'distinct'],
            'change_reason' => ['required', 'string', 'min:5', 'max:2000'],
        ])->validate();

        return DB::transaction(function () use ($data): Contract {
            $scope = Scope::from($data['scope_type']);
            $model = $scope->modelClass();
            $entity = $model::query()->whereKey($data['scope_id'])->lockForUpdate()->firstOrFail();
            $target = User::query()->findOrFail($data['user_id'])->canonical();
            $issuer = auth('web')->user()->canonical();
            $participant = null;
            if ($scope === Scope::EVENT) {
                $participant = $entity->participants()->whereIn('user_id', $target->identityIds())
                    ->where('status', \App\Modules\Event\Domain\Enums\EventParticipantStatusEnum::CONFIRMED->value)
                    ->where('confirmation_version', $entity->participation_confirmation_version)
                    ->lockForUpdate()->first();
                if ($participant === null
                    || $participant->role === \App\Modules\Event\Domain\Enums\EventParticipantRoleEnum::ORGANIZER
                    || in_array($participant->responsibility_status, [
                        \App\Modules\Event\Domain\Enums\EventResponsibilityStatusEnum::PENDING,
                        \App\Modules\Event\Domain\Enums\EventResponsibilityStatusEnum::ACCEPTED,
                    ], true)) {
                    throw ValidationException::withMessages(['user_id' => 'Выберите участника мероприятия без действующего назначения.']);
                }
            }

            $membership = app(EntityContractManager::class)->invite(
                $scope, (int) $entity->getKey(), $issuer, $target, $data['name'],
                $data['permissions'], $data['expires_at'] ?? null, $data['notes'] ?? null,
                administrative: true,
            );
            if ($participant !== null) {
                $participant->update([
                    'responsibility_requested_by_user_id' => $issuer->id,
                    'responsibility_requested_at' => now(),
                    'responsibility_responded_at' => null,
                ]);
                app(EventContractResponsibilityService::class)->linkParticipant($participant, $membership);
            }
            $contract = $membership->contract;
            DB::table('contract_change_logs')->insert([
                'contract_id' => $contract->id,
                'changed_by_user_id' => $issuer->id,
                'action' => 'created',
                'reason' => trim($data['change_reason']),
                'before' => json_encode([]),
                'after' => json_encode([
                    'scope_type' => $scope->value,
                    'scope_id' => $entity->getKey(),
                    'user_id' => $target->id,
                    'name' => $contract->name,
                    'permissions' => $data['permissions'],
                    'expires_at' => $contract->expires_at?->toIso8601String(),
                    'invitation_status' => 'pending',
                ], JSON_UNESCAPED_UNICODE),
                'created_at' => now(),
            ]);

            return $contract;
        });
    }

    public function isOwnerContract(Contract $contract): bool
    {
        return in_array($contract->membership?->access_level, ['owner', 'primary_manager'], true);
    }

    private function venueRole(Contract $contract): ?\App\Modules\Contract\Domain\Enums\VenueMembershipAccessLevelEnum
    {
        $member = $contract->membership;
        if ($member === null || ! in_array($member->scope_type, [Scope::VENUE, Scope::VENUE_COURT], true)
            || $contract->comment === \App\Modules\Venue\Domain\Models\VenueAgentAgreement::CONTRACT_MARKER) {
            return null;
        }
        $role = \App\Modules\Contract\Domain\Enums\VenueMembershipAccessLevelEnum::tryFrom($member->access_level);

        return $role !== null && $role !== \App\Modules\Contract\Domain\Enums\VenueMembershipAccessLevelEnum::OWNER
            ? $role : null;
    }

    public function mayEditRights(Contract $contract): bool
    {
        if ($this->venueRole($contract) !== null) {
            return auth('web')->user()?->canonical()->hasSystemRole(\App\Modules\Identity\Domain\Enums\UserSystemRoleEnum::SUPERADMIN) ?? false;
        }
        $member = $contract->membership;
        return $member !== null
            && ($member->access_level === 'responsible'
                || ($member->scope_type === Scope::SPORTS_SECTION && $member->access_level === 'manager'))
            && $contract->comment === EntityContractManager::COMMENT_MARKER
            && app(EntityContractManager::class)->allPermissions($member->scope_type) !== [];
    }

    /** @return array<string, string> */
    public function permissionOptions(Contract $contract): array
    {
        $member = $contract->membership;
        if ($member === null) return [];

        $role = $this->venueRole($contract);
        if ($role !== null) {
            return collect($role->allowedPermissions())
                ->reject(fn ($permission) => $member->scope_type === Scope::VENUE_COURT
                    && $permission === \App\Modules\Venue\Domain\Enums\VenuePermissionEnum::EDIT_BANNER)
                ->mapWithKeys(fn ($permission): array => [$permission->value => $permission->label()])
                ->all();
        }

        return $this->scopePermissionOptions($member->scope_type);
    }

    /** Complete contextual catalogue for inspection, not an unrestricted grant list. */
    public function contextualPermissionOptions(Contract $contract): array
    {
        $member = $contract->membership;
        if ($member === null) return [];

        $options = $this->permissionOptions($contract);
        if (in_array($member->scope_type, [Scope::VENUE, Scope::VENUE_COURT], true)) {
            $options = collect(\App\Modules\Venue\Domain\Enums\VenuePermissionEnum::cases())
                ->reject(fn ($permission): bool => $member->scope_type === Scope::VENUE_COURT
                    && $permission === \App\Modules\Venue\Domain\Enums\VenuePermissionEnum::EDIT_BANNER)
                ->mapWithKeys(fn ($permission): array => [$permission->value => $permission->label()])
                ->all();
        }
        foreach ($contract->permissions->pluck('permission') as $permission) {
            $options[$permission] ??= $permission;
        }

        return $options;
    }

    public function update(Contract $record, array $input): Contract
    {
        abort_unless($this->canManage(), 403);
        $data = Validator::make($input, [
            'name' => ['required', 'string', 'min:2', 'max:150'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'expires_at' => ['nullable', 'date'],
            'status' => ['required', Rule::in([ContractStatusEnum::ACTIVE->value, ContractStatusEnum::INACTIVE->value])],
            'permissions' => ['sometimes', 'array'],
            'permissions.*' => ['required', 'string', 'distinct'],
            'change_reason' => ['required', 'string', 'min:5', 'max:2000'],
            'cancel_pending_revision' => ['sometimes', 'boolean'],
        ])->validate();

        return DB::transaction(function () use ($record, $data): Contract {
            $revisions = app(ContractRevisionService::class);
            $contract = $revisions->lockContract((int) $record->id);
            if ($contract->comment === \App\Modules\Venue\Domain\Models\VenueAgentAgreement::CONTRACT_MARKER) {
                throw ValidationException::withMessages(['status' => 'Агентский договор изменяется в профильном разделе площадки.']);
            }
            $before = [
                'name' => $contract->name,
                'notes' => $contract->notes,
                'status' => $contract->status->value,
                'expires_at' => $contract->expires_at?->toIso8601String(),
                'permissions' => $contract->permissions->pluck('permission')->sort()->values()->all(),
            ];

            if ($data['status'] === ContractStatusEnum::INACTIVE->value
                && $contract->membership?->scope_type === Scope::SPORTS_SECTION
                && SportsSection::query()->whereKey($contract->membership->scope_id)
                    ->where('head_coach_membership_id', $contract->membership->id)->exists()) {
                throw ValidationException::withMessages([
                    'status' => 'Сначала назначьте другого главного тренера секции.',
                ]);
            }

            if ($this->isOwnerContract($contract)) {
                // Ownership is transferred via the acceptance workflow; an
                // owner contract cannot be revoked or shortened as a normal edit.
                if ($data['status'] !== $before['status']
                    || isset($data['expires_at']) && $data['expires_at'] !== '') {
                    throw ValidationException::withMessages(['status' => 'Для смены владельца используйте передачу владения.']);
                }
            } elseif ($contract->status === ContractStatusEnum::INACTIVE
                && $data['status'] === ContractStatusEnum::ACTIVE->value) {
                throw ValidationException::withMessages(['status' => 'Отозванный контракт не восстанавливается. Назначьте новый с подтверждением пользователя.']);
            }

            if (! $this->mayEditRights($contract) && array_key_exists('permissions', $data)
                && array_diff($data['permissions'], $before['permissions']) !== []) {
                throw ValidationException::withMessages(['permissions' => 'Права этого контракта назначаются в профильном разделе.']);
            }

            if ($this->mayEditRights($contract) && array_key_exists('permissions', $data)) {
                $allowed = array_keys($this->permissionOptions($contract));
                if (array_diff($data['permissions'], $allowed) !== []
                    || ($this->venueRole($contract) === null && count($data['permissions']) === count($allowed))) {
                    throw ValidationException::withMessages(['permissions' => 'Укажите допустимый набор полномочий ниже уровня владельца.']);
                }
            }

            $expiresAt = $this->isOwnerContract($contract)
                ? $contract->expires_at : ($data['expires_at'] ?? null);
            $isSectionHeadCoach = $contract->membership?->scope_type === Scope::SPORTS_SECTION
                && SportsSection::query()->whereKey($contract->membership->scope_id)
                    ->where('head_coach_membership_id', $contract->membership->id)->exists();
            if ($isSectionHeadCoach && ($expiresAt !== null
                || ($this->mayEditRights($contract) && array_diff(
                    $data['permissions'] ?? $before['permissions'], $before['permissions'],
                ) !== []))) {
                throw ValidationException::withMessages([
                    'expires_at' => 'Сначала назначьте другого главного тренера, затем измените срок или расширьте права.',
                ]);
            }
            if ($expiresAt !== null && $contract->starts_at !== null
                && \Carbon\CarbonImmutable::parse($expiresAt)->lessThanOrEqualTo($contract->starts_at)) {
                throw ValidationException::withMessages(['expires_at' => 'Окончание должно быть позже начала контракта.']);
            }

            $requested = $before['permissions'];
            if ($this->mayEditRights($contract) && array_key_exists('permissions', $data)
                && $data['status'] === ContractStatusEnum::ACTIVE->value) {
                $requested = array_values(array_unique($data['permissions']));
            }

            if ($data['cancel_pending_revision'] ?? false) {
                $revisions->cancelPending($contract);
            }

            $revisions->change($contract, [
                'name' => trim($data['name']),
                'notes' => ($data['notes'] ?? '') === '' ? null : trim($data['notes']),
                'status' => $data['status'],
                'expires_at' => $expiresAt === null ? null : \Carbon\CarbonImmutable::parse($expiresAt)->toIso8601String(),
                'permissions' => $requested,
            ], auth('web')->user()->canonical(), trim($data['change_reason']));

            return $contract->refresh();
        });
    }
}
