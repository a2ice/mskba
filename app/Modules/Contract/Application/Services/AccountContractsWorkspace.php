<?php

namespace App\Modules\Contract\Application\Services;

use App\Modules\Contract\Domain\Enums\ContractFamilyEnum;
use App\Modules\Contract\Domain\Enums\ContractMembershipScopeTypeEnum;
use App\Modules\Contract\Domain\Enums\ContractStatusEnum;
use App\Modules\Contract\Domain\Enums\VenueMembershipAccessLevelEnum;
use App\Modules\Contract\Domain\Models\Contract;
use App\Modules\Contract\Domain\Models\ContractMembership;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Identity\Domain\Enums\UserParticipationRoleAssignerEnum;
use App\Modules\Invitation\Domain\Models\AccountInvitation;
use App\Modules\Venue\Domain\Models\VenueOwnershipClaim;
use App\Modules\Venue\Domain\Enums\VenueOwnershipClaimStatusEnum;
use App\Modules\Venue\Domain\Models\VenueUserRestriction;
use App\Modules\Venue\Domain\Enums\VenueUserRestrictionTypeEnum;
use App\Modules\PlayInterest\Application\Services\VenueGroupOffers;
use App\Modules\Venue\Application\Services\VenueAccessResolver;
use App\Modules\Venue\Application\UseCases\ListAccountVenuesHandler;
use App\Modules\Venue\Domain\Enums\VenuePermissionEnum;
use App\Modules\Venue\Domain\Models\Venue;
use App\Modules\Venue\Domain\Models\VenueCourt;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

final readonly class AccountContractsWorkspace
{
    public function __construct(
        private ListAccountVenuesHandler $accountVenues,
        private VenueAccessResolver $venueAccess,
        private VenueGroupOffers $offers,
        private ContractMembershipPresenter $presenter,
    ) {}

    /**
     * Unified app collection. Keep the legacy venue workspace and authorization intact.
     * Resolve statuses before pagination; hydrate entity links only for visible cards.
     */
    public function unifiedContracts(User $user, array $filters): array
    {
        $canonical = $user->canonical();
        $ids = $canonical->identityIds();
        $contracts = Contract::query()
            ->where('family', ContractFamilyEnum::MEMBERSHIP->value)
            ->whereHas('membership', fn ($query) => $query->whereIn('user_id', $ids))
            ->with(['membership', 'verification', 'pendingRevision'])
            ->get();
        $claims = VenueOwnershipClaim::query()
            ->whereIn('applicant_user_id', $ids)
            ->whereHas('venue')
            ->with('venue')
            ->latest('id')->get()->unique('venue_id')
            ->reject(fn (VenueOwnershipClaim $claim) => $claim->status === VenueOwnershipClaimStatusEnum::APPROVED);

        $records = $contracts->map(function (Contract $contract): array {
            $membership = $contract->membership;
            $invitation = $membership?->invitation_status?->value;
            $terminated = $contract->status === ContractStatusEnum::INACTIVE
                || ($contract->expires_at !== null && $contract->expires_at->lessThanOrEqualTo(now()));
            $status = match (true) {
                $invitation === 'declined' => 'invite_declined',
                $invitation === 'revoked' => 'invite_revoked',
                $invitation === 'pending' => 'invite_pending',
                $terminated => 'inactive',
                $this->isEffective($contract) => 'active',
                default => 'awaiting',
            };

            return [
                'type' => $membership->scope_type->value,
                'status' => $status,
                'date' => $contract->created_at?->timestamp ?? 0,
                'id' => $contract->id,
                'contract' => $contract,
            ];
        })->toBase();

        $restricted = VenueUserRestriction::query()
            ->whereIn('user_id', $ids)->where('type', VenueUserRestrictionTypeEnum::OWNERSHIP_CLAIM->value)
            ->where('active_marker', true)->pluck('venue_id')->all();
        foreach ($claims as $claim) {
            $records->push([
                'type' => 'venue',
                'status' => VenueContractCardStatus::resolve([], $claim->status, in_array($claim->venue_id, $restricted))->value,
                'date' => $claim->created_at?->timestamp ?? 0,
                'id' => $claim->id,
                'claim' => $claim,
                'venue' => $claim->venue,
            ]);
        }

        // Preserve the confirmation entry point for pre-contract invitations and legacy owners.
        $venueIds = $contracts->filter(fn ($contract) => $contract->membership->scope_type === ContractMembershipScopeTypeEnum::VENUE)
            ->map(fn ($contract) => $contract->membership->scope_id)->merge($claims->pluck('venue_id'))->all();
        $invited = AccountInvitation::query()->whereIn('accepted_user_id', $ids)
            ->where('scope_type', 'venue')->where('role', 'owner')->pluck('scope_id')->all();
        $unconfirmed = array_diff(array_unique([...$invited, ...$this->venueAccess->bootstrapOwnedVenueIdsFor($canonical)]), $venueIds);
        foreach (Venue::query()->whereIn('id', $unconfirmed)->get() as $venue) {
            $records->push([
                'type' => 'venue',
                'status' => in_array($venue->id, $restricted) ? 'blocked' : 'unconfirmed',
                'date' => 0,
                'id' => $venue->id,
                'venue' => $venue,
            ]);
        }

        $types = $records->pluck('type')->unique()->all();
        $options = array_values(array_filter(ContractMembershipScopeTypeEnum::cases(), fn ($type) => in_array($type->value, $types, true)));
        $statuses = self::unifiedStatuses();
        $filtered = $records->filter(fn ($record) => empty($filters['type']) || $record['type'] === $filters['type'])
            ->filter(fn ($record) => empty($filters['status']) || $record['status'] === $filters['status'])
            ->sortByDesc(fn ($record) => [$record['date'], $record['id']])->values();
        $page = max(1, LengthAwarePaginator::resolveCurrentPage());
        $cards = $filtered->forPage($page, 12)->map(function (array $record) use ($statuses): array {
            $contract = $record['contract'] ?? null;
            $claim = $record['claim'] ?? null;
            $venue = $record['venue'] ?? null;
            $type = ContractMembershipScopeTypeEnum::from($record['type']);
            $scope = $contract ? ($this->presenter->scopesFor($contract->loadMissing('permissions'))[0] ?? null) : null;

            return [
                'title' => $scope['name'] ?? $venue?->name ?? $contract?->name ?? 'Контракт №'.$record['id'],
                'type' => $type,
                'role' => $contract ? $this->presenter->accessLevelLabelFor($contract->membership) : 'Владелец (заявитель)',
                'number' => $contract ? ($contract->number ?? $contract->id) : null,
                'starts' => $contract?->starts_at?->format('d.m.Y'),
                'expires' => $contract?->expires_at?->format('d.m.Y'),
                'is_contract' => $contract !== null,
                'pending_revision' => $contract?->pendingRevision?->version,
                'comment' => $contract && $contract->comment !== EntityContractManager::COMMENT_MARKER
                    ? $contract->comment : $claim?->decision_reason,
                'details_url' => $contract ? route('account.contracts.show', $contract->id)
                    : route('account.venue-contracts.show', array_filter(['venue' => $venue->id, 'claim' => $claim?->public_id])),
                'entity_url' => $scope['url'] ?? ($venue ? route('venues.show', $venue->routeIdentifier()) : null),
                'status' => $statuses[$record['status']],
            ];
        })->values();

        return [
            'contracts' => new LengthAwarePaginator($cards, $filtered->count(), 12, $page,
                ['path' => LengthAwarePaginator::resolveCurrentPath(), 'query' => request()->query()]),
            'contractTypes' => $options,
            'unifiedStatuses' => $statuses,
        ];
    }

    /** @return array<string,array{label:string,tone:string,venue_only:bool}> */
    public static function unifiedStatuses(): array
    {
        $options = [];
        foreach (VenueContractCardStatus::cases() as $status) {
            $options[$status->value] = [
                'label' => $status->label(),
                'tone' => $status->tone(),
                'venue_only' => ! in_array($status->value, ['active', 'inactive', 'awaiting'], true),
            ];
        }
        return $options + [
            'invite_pending' => ['label' => 'Ожидает подтверждения', 'tone' => 'warning', 'venue_only' => false],
            'invite_declined' => ['label' => 'Приглашение отклонено', 'tone' => 'danger', 'venue_only' => false],
            'invite_revoked' => ['label' => 'Приглашение отозвано', 'tone' => 'danger', 'venue_only' => false],
        ];
    }

    /** Only membership contracts belonging to the canonical user's identities. */
    public function contracts(User $user, array $filters): LengthAwarePaginator
    {
        $ids = $user->canonical()->identityIds();
        $query = Contract::query()
            ->where('family', ContractFamilyEnum::MEMBERSHIP->value)
            ->whereHas('membership', function ($query) use ($ids, $filters): void {
                $query->whereIn('user_id', $ids);
                if (! empty($filters['type'])) {
                    $query->where('scope_type', $filters['type']);
                }
            })
            ->with(['membership', 'permissions', 'assignedByUser', 'verification', 'evidenceDocuments', 'pendingRevision'])
            ->orderByDesc('id');

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        $page = $query->paginate(12)->withQueryString();
        $page->getCollection()->transform(function (Contract $contract) use ($user): array {
            return [
                'contract' => $contract,
                'scopes' => $this->presenter->scopesFor($contract),
                'access_label' => $this->presenter->accessLevelLabelFor($contract->membership),
                'can_respond' => $contract->comment === EntityContractManager::COMMENT_MARKER,
                'can_manage' => ($contract->membership?->scope_type !== null)
                    && (function () use ($contract, $user): bool {
                        $manager = app(EntityContractManager::class);
                        $permission = $manager->managePermission($contract->membership->scope_type);
                        return $permission !== null && $manager->allows($user,
                            $contract->membership->scope_type, (int) $contract->membership->scope_id, $permission);
                    })(),
            ];
        });

        return $page;
    }

    /**
     * Returns venue cards only for actual owned/bootstrap venues and contracts
     * belonging to the viewer, including historical (inactive) contracts.
     * Court-scoped membership is never misrepresented as a venue-level grant.
     */
    public function venues(User $user, array $filters): LengthAwarePaginator
    {
        $canonical = $user->canonical();
        $memberships = ContractMembership::query()
            ->whereIn('user_id', $canonical->identityIds())
            ->whereIn('scope_type', [
                ContractMembershipScopeTypeEnum::VENUE->value,
                ContractMembershipScopeTypeEnum::VENUE_COURT->value,
            ])
            ->with(['contract.permissions', 'contract.assignedByUser'])
            ->get()
            ->filter(fn (ContractMembership $m): bool =>
                $m->contract?->family === ContractFamilyEnum::MEMBERSHIP);

        $courtIds = $memberships
            ->filter(fn (ContractMembership $m): bool =>
                $m->scope_type === ContractMembershipScopeTypeEnum::VENUE_COURT)
            ->pluck('scope_id')->all();
        $courtVenues = VenueCourt::query()->whereIn('id', $courtIds)
            ->pluck('venue_id', 'id');

        $byVenue = [];
        foreach ($memberships as $membership) {
            $venueId = $membership->scope_type === ContractMembershipScopeTypeEnum::VENUE
                ? (int) $membership->scope_id
                : (int) ($courtVenues[$membership->scope_id] ?? 0);
            if ($venueId > 0) {
                $byVenue[$venueId][] = $membership;
            }
        }

        $bootstrap = $this->venueAccess->bootstrapOwnedVenueIdsFor($canonical);
        // A pending ownership invitation/claim must be visible before a contract exists.
        $invitedVenueIds = AccountInvitation::query()
            ->whereIn('accepted_user_id', $canonical->identityIds())
            ->where('scope_type', 'venue')->pluck('scope_id')->all();
        $claims = VenueOwnershipClaim::query()
            ->whereIn('applicant_user_id', $canonical->identityIds())
            ->latest('id')->get()->unique('venue_id')->keyBy('venue_id');
        $claimVenueIds = $claims->keys()->all();
        $restrictions = VenueUserRestriction::query()
            ->whereIn('user_id', $canonical->identityIds())
            ->where('type', VenueUserRestrictionTypeEnum::OWNERSHIP_CLAIM->value)
            ->where('active_marker', true)->get()->keyBy('venue_id');
        $venueIds = array_values(array_unique([...array_keys($byVenue), ...$bootstrap, ...$invitedVenueIds, ...$claimVenueIds]));
        $legacy = collect($this->accountVenues->handle($canonical))->keyBy('id');

        $cards = Venue::query()->whereIn('id', $venueIds)->orderBy('name')->get()
            ->map(function (Venue $venue) use ($byVenue, $bootstrap, $legacy, $canonical, $claims, $restrictions): array {
                $contracts = collect($byVenue[$venue->id] ?? [])
                    ->sortByDesc(fn (ContractMembership $m): int =>
                        $this->isEffective($m->contract) ? 1000000000 + $m->contract->id : $m->contract->id)
                    ->map(function (ContractMembership $membership): array {
                        $contract = $membership->contract;
                        $effective = $this->isEffective($contract);
                        $granted = $contract->permissions->pluck('permission')->all();
                        $role = VenueMembershipAccessLevelEnum::tryFrom($membership->access_level);
                        $isVenue = $membership->scope_type === ContractMembershipScopeTypeEnum::VENUE;
                        return [
                            'id' => $contract->id,
                            'number' => $contract->number,
                            'status' => $contract->status->label(),
                            'effective' => $effective,
                            'terminated' => $contract->status === ContractStatusEnum::INACTIVE
                                || ($contract->expires_at !== null && $contract->expires_at->lessThanOrEqualTo(now())),
                            'role' => $role?->label() ?? $membership->access_level,
                            'scope' => $membership->scope_type->label(),
                            'assigned_by' => $contract->assignedByUser?->name
                                ?? ($contract->assigned_by
                                    ? 'Пользователь #'.$contract->assigned_by
                                    : (UserParticipationRoleAssignerEnum::tryFrom((string) $contract->assigner)?->label() ?? 'Не указано')),
                            'assigned_at' => $contract->assigned_at?->format('d.m.Y H:i'),
                            'created_at' => $contract->created_at?->format('d.m.Y H:i'),
                            'starts_at' => $contract->starts_at?->format('d.m.Y H:i'),
                            'expires_at' => $contract->expires_at?->format('d.m.Y H:i'),
                            'permissions' => array_map(static function (VenuePermissionEnum $permission) use ($granted, $effective, $role, $isVenue): array {
                                $allowed = in_array($permission->value, $granted, true);
                                // Match the legacy owner/admin override in VenueGroupOffers::canManage.
                                if ($isVenue && $permission === VenuePermissionEnum::MANAGE_GROUP_OFFERS
                                    && in_array($role, [VenueMembershipAccessLevelEnum::OWNER, VenueMembershipAccessLevelEnum::ADMIN], true)) {
                                    $allowed = true;
                                }
                                return ['label' => $permission->label(), 'code' => $permission->value, 'active' => $effective && $allowed];
                            }, VenuePermissionEnum::cases()),
                        ];
                    })->values()->all();

                $claim = $claims->get($venue->id);
                $restriction = $restrictions->get($venue->id);
                $displayStatus = VenueContractCardStatus::resolve($contracts, $claim?->status, $restriction !== null);

                return [
                    'display_status' => $displayStatus,
                    'venue' => $venue,
                    'claim' => $claims->get($venue->id),
                    'restriction' => $restrictions->get($venue->id),
                    'legacy' => $legacy->get($venue->id),
                    'contracts' => $contracts,
                    'bootstrap' => in_array($venue->id, $bootstrap, true),
                    'manage_offers' => $this->offers->canManage($canonical, $venue),
                    'effective' => collect($contracts)->contains(fn (array $c): bool => $c['effective']),
                ];
            });

        $q = trim((string) ($filters['q'] ?? ''));
        $filtered = $cards->filter(static function (array $card) use ($filters, $q): bool {
            $venue = $card['venue'];
            if (! empty($filters['specialization']) && $venue->type->value !== $filters['specialization']) {
                return false;
            }
            if (! empty($filters['status'])) {
                $status = $filters['status'];
                // Retain the old no-contract deep link; the new options match visible badges.
                if ($status === 'none' ? $card['contracts'] !== [] : $card['display_status']->value !== $status) {
                    return false;
                }
            }
            if ($q !== '' && mb_stripos($venue->name.' '.$venue->alias.' '.$venue->raw_address, $q) === false) {
                return false;
            }
            return true;
        })->values();

        $page = max(1, LengthAwarePaginator::resolveCurrentPage());
        return (new LengthAwarePaginator(
            $filtered->forPage($page, 12)->values(),
            $filtered->count(),
            12,
            $page,
            ['path' => LengthAwarePaginator::resolveCurrentPath(), 'query' => request()->query()],
        ));
    }

    private function isEffective(Contract $contract): bool
    {
        $now = now();
        return app(ContractAssurance::class)->allows($contract)
            && $contract->status === ContractStatusEnum::ACTIVE
            && ($contract->starts_at === null || $contract->starts_at->lessThanOrEqualTo($now))
            && ($contract->expires_at === null || $contract->expires_at->greaterThan($now));
    }
}
