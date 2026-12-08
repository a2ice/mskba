<?php

namespace App\Modules\Invitation\Application\Services;

use App\Modules\Contract\Domain\Enums\ContractFamilyEnum;
use App\Modules\Contract\Domain\Enums\ContractMembershipScopeTypeEnum as Scope;
use App\Modules\Contract\Domain\Enums\ContractStatusEnum;
use App\Modules\Contract\Domain\Models\ContractMembership;
use App\Modules\Identity\Domain\Enums\UserParticipationRoleAssignerEnum;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Team\Domain\Enums\TeamInvitationStatusEnum;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

/**
 * Read adapter for existing group membership offers. Membership and contract
 * are authoritative; never create a second invitation or grant trust here.
 * Historical terminal memberships cannot reliably distinguish invitations
 * from independent applications/assignments, so only pending offers appear.
 */
final class GroupInvitationWorkspace
{
    public function types(): array
    {
        if (! config('features.invitations.group_membership_workspace')) {
            return [];
        }

        return array_filter([
            'team' => 'Команды',
            'section' => config('features.sports_sections.enabled') ? 'Секции' : null,
        ]);
    }

    public function visibleTypes(User $user): array
    {
        $scopes = $this->visible($user)->distinct()->pluck('scope_type')
            ->map(fn ($scope): string => in_array($scope, [Scope::TEAM, Scope::TEAM->value], true) ? 'team' : 'section')->all();

        return array_intersect_key($this->types(), array_flip($scopes));
    }

    public function page(User $user, string $direction, ?string $type, ?string $status): LengthAwarePaginator
    {
        $query = $this->base();
        $ids = $user->identityIds();
        if ($direction === 'incoming') {
            $query->whereIn('user_id', $ids);
        } else {
            $query->whereHas('contract', fn (Builder $contract) => $contract->whereIn('assigned_by', $ids));
        }

        if ($type !== null && $type !== '') {
            if (! array_key_exists($type, $this->types())) {
                $query->whereRaw('1 = 0');
            } else {
                $query->where('scope_type', $type === 'team' ? Scope::TEAM->value : Scope::SPORTS_SECTION->value);
            }
        }
        if ($status === 'expired') {
            $query->whereHas('contract', fn (Builder $contract) => $contract->whereNotNull('expires_at')->where('expires_at', '<=', now()));
        } elseif ($status === 'pending') {
            $query->whereHas('contract', fn (Builder $contract) => $contract->where(fn (Builder $q) => $q
                ->whereNull('expires_at')->orWhere('expires_at', '>', now())));
        } elseif ($status !== null && $status !== '') {
            $query->whereRaw('1 = 0');
        }

        return $query->with('contract')->latest('id')->paginate(20, ['*'], 'group_page')->withQueryString();
    }

    private function visible(User $user): Builder
    {
        $ids = $user->identityIds();

        return $this->base()->where(fn (Builder $query) => $query->whereIn('user_id', $ids)
            ->orWhereHas('contract', fn (Builder $contract) => $contract->whereIn('assigned_by', $ids)));
    }

    private function base(): Builder
    {
        $types = $this->types();

        return ContractMembership::query()
            ->where('invitation_status', TeamInvitationStatusEnum::PENDING->value)
            ->whereNotIn('access_level', ['owner', 'owner_candidate', 'primary_manager'])
            ->where(function (Builder $query) use ($types): void {
                $query->whereRaw('1 = 0');
                if (isset($types['team'])) {
                    $query->orWhere(fn (Builder $q) => $q->where('scope_type', Scope::TEAM->value)
                        ->whereHas('contract', fn (Builder $contract) => $contract
                            ->whereIn('status', [ContractStatusEnum::ACTIVE->value, ContractStatusEnum::INACTIVE->value])));
                }
                if (isset($types['section'])) {
                    $query->orWhere(fn (Builder $q) => $q->where('scope_type', Scope::SPORTS_SECTION->value)
                        ->where('access_level', 'manager')->whereJsonContains('sport_roles', 'coach')
                        ->whereHas('contract', fn (Builder $contract) => $contract->where('status', ContractStatusEnum::ACTIVE->value)));
                }
            })
            ->whereHas('contract', fn (Builder $contract) => $contract
                ->where('family', ContractFamilyEnum::MEMBERSHIP->value)
                ->where('assigner', UserParticipationRoleAssignerEnum::USER->value)
                ->whereNotNull('assigned_by')
                ->whereColumn('contracts.assigned_by', '!=', 'contract_memberships.user_id'));
    }
}
