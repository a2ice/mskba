<?php

namespace App\Modules\Contract\Application\Services;

use App\Modules\Contract\Domain\Enums\ContractMembershipScopeTypeEnum as Scope;
use App\Modules\Contract\Domain\Enums\ContractStatusEnum;
use App\Modules\Contract\Domain\Models\Contract;
use App\Modules\Contract\Domain\Models\ContractMembership;
use App\Modules\Contract\Domain\Models\ContractRevision;
use App\Modules\Event\Application\Services\EventContractResponsibilityService;
use App\Modules\Identity\Application\Services\BackofficePermissionManager;
use App\Modules\Identity\Domain\Enums\UserOperationalPermissionEnum as Permission;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Notification\Application\DTO\CreateUserNotificationDTO;
use App\Modules\Notification\Application\UseCases\CreateUserNotificationHandler;
use App\Modules\Notification\Domain\Enums\UserNotificationTypeEnum;
use App\Modules\Team\Domain\Enums\TeamInvitationStatusEnum;
use App\Modules\Venue\Application\Services\VenueCommercialAccess;
use App\Modules\Venue\Domain\Enums\VenuePermissionEnum;
use App\Modules\Venue\Domain\Models\Venue;
use App\Modules\Venue\Domain\Models\VenueCourt;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Current contract columns and permissions remain the effective projection.
 * A pending immutable revision is never an ACL source. No historic consent
 * timestamp is inferred when recording the existing effective projection.
 */
final class ContractRevisionService
{
    /** Lock in domain entity -> membership -> contract order. */
    public function lockContract(int $id): Contract
    {
        $this->assertTransaction();
        $hint = ContractMembership::query()->where('contract_id', $id)->first();
        if ($hint !== null) {
            $this->lockScope($hint);
            $member = ContractMembership::query()->whereKey($hint->id)->lockForUpdate()->firstOrFail();
            abort_unless((int) $member->contract_id === $id
                && $member->scope_type === $hint->scope_type
                && (int) $member->scope_id === (int) $hint->scope_id, 409);
        }

        return Contract::query()->whereKey($id)->lockForUpdate()->firstOrFail()
            ->load(['membership', 'permissions', 'verification']);
    }

    private function lockScope(ContractMembership $member): void
    {
        if ($member->scope_type === Scope::VENUE_COURT) {
            $court = VenueCourt::query()->findOrFail($member->scope_id);
            Venue::query()->whereKey($court->venue_id)->lockForUpdate()->firstOrFail();
            VenueCourt::query()->whereKey($court->id)->lockForUpdate()->firstOrFail();
        } elseif (($model = $member->scope_type->modelClass()) !== null) {
            $model::query()->whereKey($member->scope_id)->lockForUpdate()->firstOrFail();
        }
    }

    public function snapshot(Contract $contract): array
    {
        $contract->load(['membership', 'permissions', 'verification']);
        $member = $contract->membership;

        return [
            'name' => $contract->name,
            'notes' => $contract->notes,
            'status' => $contract->status->value,
            'starts_at' => $contract->starts_at?->toIso8601String(),
            'expires_at' => $contract->expires_at?->toIso8601String(),
            'permissions' => $contract->permissions->pluck('permission')->sort()->values()->all(),
            'membership_id' => $member?->id,
            'user_id' => $member?->user_id,
            'scope_type' => $member?->scope_type?->value,
            'scope_id' => $member?->scope_id,
            'role' => $member?->access_level,
            'invitation_status' => $member?->invitation_status?->value,
            'legal_nature' => $contract->legal_nature,
            'verification_requirement' => $contract->verification_requirement,
            'comment' => $contract->comment,
        ];
    }

    /**
     * Caller holds contract and domain locks and has validated the requested
     * conditions, including role ceiling and authority. The new snapshot must
     * not alter identity, scope, assurance or the existing consent marker.
     */
    public function change(Contract $contract, array $desired, User $actor, string $reason, string $origin = 'backoffice'): ?ContractRevision
    {
        $this->assertTransaction();
        $before = $this->snapshot($contract);
        $desired = array_replace($before, $desired);
        $desired['permissions'] = collect($desired['permissions'])->unique()->sort()->values()->all();
        $actor = $actor->canonical();
        $currentPending = $contract->revisions()->where('state', 'pending')->lockForUpdate()->first();

        if ($before === $desired) {
            return $currentPending;
        }
        if ($currentPending !== null && $currentPending->snapshot == $desired
            && $currentPending->base_snapshot == $before) {
            return $currentPending;
        }

        $this->ensureBaseline($contract, $before);
        $this->cancelPending($contract);
        $isActive = $before['status'] === 'active' && $desired['status'] === 'active';
        $member = $contract->membership;
        // Generic delegated memberships require initial acceptance. Historic
        // commercial venue grants may have NULL invitation_status; their
        // existing valid rights stay intact, but a new expansion needs consent.
        $hasExistingGrant = $member !== null && (
            $member->invitation_status === TeamInvitationStatusEnum::ACCEPTED
            || ($member->invitation_status === null && in_array($member->scope_type, [Scope::VENUE, Scope::VENUE_COURT], true)
                && $contract->comment !== EntityContractManager::COMMENT_MARKER)
        );
        $extension = $before['expires_at'] !== null && ($desired['expires_at'] === null
            || CarbonImmutable::parse($desired['expires_at'])->greaterThan(CarbonImmutable::parse($before['expires_at'])));
        $expansion = array_diff($desired['permissions'], $before['permissions']) !== [] || $extension
            || $desired['role'] !== $before['role'];
        $materialVerifiedChange = $contract->verification_requirement === 'required'
            && ($desired['name'] !== $before['name'] || $desired['notes'] !== $before['notes']);
        $needsConsent = $isActive && $hasExistingGrant
            && ! in_array($member->access_level, ['owner', 'primary_manager', 'owner_candidate'], true)
            && ($expansion || $materialVerifiedChange);

        if ($needsConsent) {
            // Restriction wins even in a mixed edit; do not allow declining a
            // proposal to recover an administratively removed capability.
            $restricted = $before;
            $restricted['permissions'] = array_values(array_intersect($before['permissions'], $desired['permissions']));
            if (! $extension) {
                $restricted['expires_at'] = $desired['expires_at'];
            }
            if ($restricted !== $before) {
                $this->apply($contract, $restricted);
                $restricted = $this->snapshot($contract);
                $this->record($contract, $before, $restricted, 'applied', $origin, $actor, $reason);
            }

            $proposal = $this->record($contract, $restricted, $desired, 'pending', $origin, $actor, $reason);
            $recipientId = (int) $member->user_id;
            DB::afterCommit(static function () use ($recipientId, $contract): void {
                app(CreateUserNotificationHandler::class)->handle(new CreateUserNotificationDTO(
                    userId: $recipientId,
                    type: UserNotificationTypeEnum::REMINDER,
                    title: 'Новая редакция контракта',
                    body: 'Рассмотрите новые условия. Ранее согласованные права сохраняются, кроме явно отозванных.',
                    actionUrl: route('account.contracts.show', $contract->id),
                    actionText: 'Рассмотреть',
                ));
            });

            return $proposal;
        }

        $this->apply($contract, $desired);
        $this->record($contract, $before, $this->snapshot($contract), 'applied', $origin, $actor, $reason);

        return null;
    }

    public function cancelPending(Contract $contract): void
    {
        $this->assertTransaction();
        $contract->revisions()->where('state', 'pending')->update(['state' => 'superseded']);
    }

    /** Only the actual recipient may answer the exact proposed revision. */
    public function respond(int $contractId, int $revisionId, User $actor, bool $accept): ContractRevision
    {
        return DB::transaction(function () use ($contractId, $revisionId, $actor, $accept): ContractRevision {
            $contract = $this->lockContract($contractId);
            $member = $contract->membership;
            $revision = $contract->revisions()->whereKey($revisionId)->lockForUpdate()->firstOrFail();
            $actorId = $actor->canonical()->id;
            $proposerId = User::query()->find($revision->proposed_by_user_id)?->canonical()->id;
            User::query()->whereIn('id', array_filter([$actorId, $proposerId]))->orderBy('id')->lockForUpdate()->get();
            $actor = User::query()->findOrFail($actorId);
            abort_unless($member !== null && $actor->canonical_user_id === null
                && ! $actor->trashed() && ! $actor->isBlocked() && ! $actor->isAnonymized()
                && ($member->scope_type === Scope::EVENT || $actor->isConfirmed())
                && $actor->isSameIdentity((int) $member->user_id), 403);

            if (in_array($revision->state, ['accepted', 'declined'], true)) {
                abort_unless($revision->state === ($accept ? 'accepted' : 'declined')
                    && $actor->isSameIdentity((int) $revision->responded_by_user_id), 409);
                return $revision;
            }

            abort_unless($revision->state === 'pending'
                && $contract->status === ContractStatusEnum::ACTIVE
                && $this->snapshot($contract) == $revision->base_snapshot, 409);
            if ($accept) {
                $this->assertCurrentAuthority($revision, $contract);
                $desired = $revision->snapshot;
                abort_if($desired['expires_at'] !== null
                    && CarbonImmutable::parse($desired['expires_at'])->lessThanOrEqualTo(now()), 410);
                // No specialized owner/agent transfer through this endpoint.
                abort_if(in_array($member->access_level, ['owner', 'primary_manager', 'owner_candidate'], true), 403);
                $this->assertValidProposedRole($contract, $desired);
                $this->apply($contract, $desired);
                if ($contract->verification_requirement === 'required') {
                    // Previous approval is not evidence for the amended terms.
                    $contract->verification()->updateOrCreate([], [
                        'status' => 'pending', 'verified_at' => null, 'expires_at' => null,
                        'source_type' => null, 'source_id' => null, 'reviewer_user_id' => null,
                        'decision_reason' => 'Изменена редакция контракта',
                    ]);
                }
                $revision->update(['state' => 'accepted', 'effective_at' => now()]);
            } else {
                $revision->update(['state' => 'declined']);
            }
            $revision->update(['responded_by_user_id' => $actor->id, 'responded_at' => now()]);
            $this->audit($contract, $revision, $actor, $accept ? 'revision_accepted' : 'revision_declined');

            return $revision->refresh();
        }, 3);
    }

    private function assertCurrentAuthority(ContractRevision $revision, Contract $contract): void
    {
        $proposer = User::query()->find($revision->proposed_by_user_id)?->canonical();
        abort_unless($proposer !== null && $proposer->isConfirmed() && ! $proposer->isBlocked()
            && ! $proposer->trashed() && ! $proposer->isAnonymized(), 403);
        if ($revision->origin === 'backoffice') {
            $access = app(BackofficePermissionManager::class);
            abort_unless($access->allows($proposer, Permission::BACKOFFICE_ACCESS)
                && $access->allows($proposer, Permission::BACKOFFICE_CONTRACT_MANAGE), 403);
            // The backoffice editor allows a contract manager to amend terms
            // (including expiry), but reserves commercial role/grant expansion
            // for superadmins. Recheck that same boundary, not the scope alone.
            $changesCommercialGrants = $revision->snapshot['role'] !== $revision->base_snapshot['role']
                || array_diff($revision->snapshot['permissions'], $revision->base_snapshot['permissions']) !== [];
            if ($changesCommercialGrants
                && in_array($contract->membership->scope_type, [Scope::VENUE, Scope::VENUE_COURT], true)
                && \App\Modules\Contract\Domain\Enums\VenueMembershipAccessLevelEnum::tryFrom($contract->membership->access_level) !== null) {
                abort_unless($proposer->hasSystemRole(\App\Modules\Identity\Domain\Enums\UserSystemRoleEnum::SUPERADMIN), 403);
            }

            return;
        }
        abort_unless($revision->origin === 'venue', 403);
        $member = $contract->membership;
        $access = app(VenueCommercialAccess::class);
        $allowed = match ($member->scope_type) {
            Scope::VENUE => $access->allows($proposer, Venue::query()->findOrFail($member->scope_id), VenuePermissionEnum::MANAGE_MEMBERSHIPS),
            Scope::VENUE_COURT => $access->allowsForCourt($proposer, VenueCourt::query()->findOrFail($member->scope_id), VenuePermissionEnum::MANAGE_MEMBERSHIPS),
            default => false,
        };
        abort_unless($allowed, 403);
        foreach ([VenuePermissionEnum::EDIT, VenuePermissionEnum::EDIT_BANNER] as $permission) {
            if (! in_array($permission->value, array_diff($revision->snapshot['permissions'], $revision->base_snapshot['permissions']), true)) continue;
            abort_unless($member->scope_type === Scope::VENUE
                ? $access->allows($proposer, Venue::query()->findOrFail($member->scope_id), $permission)
                : $access->allowsForCourt($proposer, VenueCourt::query()->findOrFail($member->scope_id), $permission), 403);
        }
    }

    private function assertValidProposedRole(Contract $contract, array $desired): void
    {
        $member = $contract->membership;
        if (! in_array($member->scope_type, [Scope::VENUE, Scope::VENUE_COURT], true)) {
            return;
        }
        $role = \App\Modules\Contract\Domain\Enums\VenueMembershipAccessLevelEnum::tryFrom($desired['role']);
        if ($role === null) {
            // Generic delegated responsible contracts use their own catalogue.
            abort_unless($desired['role'] === $member->access_level
                && array_diff($desired['permissions'], app(EntityContractManager::class)->allPermissions($member->scope_type)) === [], 409);

            return;
        }
        $allowed = collect($role->allowedPermissions())
            ->reject(fn ($permission) => $member->scope_type === Scope::VENUE_COURT && $permission === VenuePermissionEnum::EDIT_BANNER)
            ->map(fn ($permission) => $permission->value)->all();
        abort_unless($role !== \App\Modules\Contract\Domain\Enums\VenueMembershipAccessLevelEnum::OWNER
            && array_diff($desired['permissions'], $allowed) === [], 409);
        if ($desired['role'] !== $member->access_level) {
            abort_if(ContractMembership::query()->where('scope_type', $member->scope_type->value)
                ->where('scope_id', $member->scope_id)->where('id', '!=', $member->id)
                ->where('access_level', $desired['role'])
                ->whereIn('user_id', User::query()->findOrFail($member->user_id)->canonical()->identityIds())
                ->whereHas('contract', fn ($query) => $query->where('status', 'active')
                    ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now())))
                ->exists(), 409);
        }
    }

    private function ensureBaseline(Contract $contract, array $before): void
    {
        if (! $contract->revisions()->exists()) {
            $contract->revisions()->create([
                'version' => 1, 'state' => 'applied', 'origin' => 'legacy',
                'base_snapshot' => $before, 'snapshot' => $before,
                'reason' => 'Состояние контракта до включения версионности',
            ]);
        }
    }

    private function record(Contract $contract, array $base, array $desired, string $state, string $origin, User $actor, string $reason): ContractRevision
    {
        $revision = $contract->revisions()->create([
            'version' => (int) $contract->revisions()->max('version') + 1,
            'state' => $state, 'origin' => $origin, 'base_snapshot' => $base, 'snapshot' => $desired,
            'reason' => $reason, 'proposed_by_user_id' => $actor->id,
            'effective_at' => $state === 'applied' ? now() : null,
        ]);
        $this->audit($contract, $revision, $actor, $state === 'pending' ? 'revision_proposed' : 'revision_applied');

        return $revision;
    }

    private function apply(Contract $contract, array $desired): void
    {
        $contract->update([
            'name' => $desired['name'], 'notes' => $desired['notes'],
            'status' => $desired['status'], 'expires_at' => $desired['expires_at'],
        ]);
        $contract->permissions()->whereNotIn('permission', $desired['permissions'])->delete();
        $existing = $contract->permissions()->pluck('permission')->all();
        foreach (array_diff($desired['permissions'], $existing) as $permission) {
            $contract->permissions()->create(['permission' => $permission]);
        }
        $member = $contract->membership;
        if ($member !== null) {
            if ($member->access_level !== $desired['role']) {
                $member->update(['access_level' => $desired['role']]);
            }
            if ($desired['status'] === 'inactive' && $member->invitation_status !== TeamInvitationStatusEnum::REVOKED) {
                $member->update(['invitation_status' => TeamInvitationStatusEnum::REVOKED]);
            }
            if ($member->scope_type === Scope::EVENT) {
                app(EventContractResponsibilityService::class)->syncParticipant($member->refresh());
            }
        }
        $contract->refresh();
    }

    private function audit(Contract $contract, ContractRevision $revision, User $actor, string $action): void
    {
        DB::table('contract_change_logs')->insert([
            'contract_id' => $contract->id, 'changed_by_user_id' => $actor->id,
            'action' => $action, 'reason' => $revision->reason,
            'before' => json_encode($revision->base_snapshot, JSON_UNESCAPED_UNICODE),
            'after' => json_encode($revision->snapshot, JSON_UNESCAPED_UNICODE),
            'created_at' => now(),
        ]);
    }

    private function assertTransaction(): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Contract revision mutations require a transaction.');
        }
    }
}
