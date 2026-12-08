<?php

namespace App\Modules\Identity\Application\Services;

use App\Modules\Contract\Application\Services\ContractAssurance;
use App\Modules\Contract\Domain\Enums\ContractFamilyEnum;
use App\Modules\Contract\Domain\Enums\ContractMembershipScopeTypeEnum;
use App\Modules\Contract\Domain\Enums\ContractStatusEnum;
use App\Modules\Contract\Domain\Models\ContractMembership;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Notification\Application\Services\DirectMessageBlockService;
use App\Modules\SportsSection\Domain\Enums\SportsSectionStatusEnum;
use App\Modules\SportsSection\Domain\Enums\TraineeMembershipStatusEnum;
use App\Modules\SportsSection\Domain\Models\SectionTraineeMembership;
use App\Modules\SportsSection\Domain\Models\SportsSection;
use App\Modules\Team\Domain\Enums\TeamInvitationStatusEnum;
use App\Modules\Team\Domain\Enums\TeamStatusEnum;
use App\Modules\Team\Domain\Models\Team;
use Illuminate\Database\Eloquent\Builder;

/**
 * Existing shared active group membership remains an independent source.
 * When enabled, directed personal trust is an additional privacy source:
 * subject -> viewer. The inverse candidate lookup uses the same direction.
 */
final class UserConnectionAccessService
{
    public function allows(User $subject, User $viewer): bool
    {
        $subject = $subject->canonical();
        $viewer = $viewer->canonical();

        if ($subject->isSameIdentity($viewer)
            || $subject->trashed() || $viewer->trashed()
            || $subject->isBlocked() || $viewer->isBlocked()) {
            return false;
        }

        if ($this->directedEnabled()) {
            if (! $this->available($subject) || ! $this->available($viewer)
                || app(DirectMessageBlockService::class)->blockedBetween($subject, $viewer)) {
                return false;
            }
            if (app(RecordedTrustDirectory::class)->peers($subject)->whereKey($viewer->id)->exists()) {
                return true;
            }
        }

        $subjectScopes = $this->groupScopes($subject);

        return $subjectScopes !== []
            && array_intersect_key($subjectScopes, $this->groupScopes($viewer)) !== [];
    }

    /** @return list<int> Canonical user IDs for server-side candidate search. */
    public function connectedCanonicalIds(User $viewer): array
    {
        $viewer = $viewer->canonical();
        if ($this->directedEnabled() && ! $this->available($viewer)) {
            return [];
        }
        $scopes = $this->groupScopes($viewer);
        $personalIds = $this->directedEnabled()
            ? app(RecordedTrustDirectory::class)->peers($viewer, inverse: true)->pluck('id')->all()
            : [];
        if ($scopes === []) {
            return array_map('intval', $personalIds);
        }

        $teamIds = [];
        $sectionIds = [];
        foreach ($scopes as $key => $scopeId) {
            if (str_starts_with($key, 'team:')) {
                $teamIds[] = $scopeId;
            } else {
                $sectionIds[] = $scopeId;
            }
        }

        $memberIds = $this->activeContractMembers()
            ->where(function (Builder $query) use ($teamIds, $sectionIds): void {
                if ($teamIds !== []) {
                    $query->orWhere(fn (Builder $q) => $q
                        ->where('scope_type', ContractMembershipScopeTypeEnum::TEAM->value)
                        ->whereIn('scope_id', $teamIds));
                }
                if ($sectionIds !== []) {
                    $query->orWhere(fn (Builder $q) => $q
                        ->where('scope_type', ContractMembershipScopeTypeEnum::SPORTS_SECTION->value)
                        ->whereIn('scope_id', $sectionIds));
                }
            })
            ->pluck('user_id')
            ->all();

        if ($sectionIds !== []) {
            $memberIds = array_merge($memberIds, SectionTraineeMembership::query()
                ->whereIn('sports_section_id', $sectionIds)
                ->where('status', TraineeMembershipStatusEnum::ACTIVE->value)
                ->whereHas('section', fn (Builder $section) => $section
                    ->where('status', SportsSectionStatusEnum::ACTIVE->value))
                ->pluck('user_id')
                ->all());
        }

        if ($this->directedEnabled()) {
            // Derive group roots from live physical memberships; do not
            // mistake a deleted alias for a current membership or a blocked
            // alias for a blocked canonical root.
            $groupRoots = User::query()->whereIn('id', array_unique($memberIds))
                ->get(['id', 'canonical_user_id'])
                ->map(fn (User $user): int => (int) ($user->canonical_user_id ?: $user->id))->all();
            $roots = array_values(array_unique([...$groupRoots, ...$personalIds]));
            $query = User::query()->whereIn('users.id', $roots)->whereNull('users.canonical_user_id')
                ->whereNull('users.anonymized_at')->where('users.status', '!=', 'blocked')
                ->whereKeyNot($viewer->id);

            return app(RecordedTrustDirectory::class)->withoutBlocks($query, $viewer)
                ->pluck('id')->map(fn ($id): int => (int) $id)->all();
        }

        if ($memberIds === []) {
            return [];
        }

        return User::query()
            ->whereIn('id', array_unique($memberIds))
            ->where('status', '!=', 'blocked')
            ->get(['id', 'canonical_user_id'])
            ->map(fn (User $user): int => (int) ($user->canonical_user_id ?: $user->id))
            ->reject(fn (int $id): bool => in_array($id, $viewer->identityIds(), true))
            ->unique()
            ->values()
            ->all();
    }

    private function directedEnabled(): bool
    {
        return (bool) config('features.invitations.directed_trust_privacy');
    }

    private function available(User $user): bool
    {
        return User::query()->whereKey($user->id)->whereNull('canonical_user_id')
            ->whereNull('anonymized_at')->where('status', '!=', 'blocked')->exists();
    }

    /** @return array<string, int> */
    private function groupScopes(User $user): array
    {
        $user = $user->canonical();
        if ($user->trashed() || $user->isBlocked()) {
            return [];
        }

        $groups = [];
        foreach ($this->activeContractMembers()
            ->whereIn('user_id', $user->identityIds())
            ->get(['scope_type', 'scope_id']) as $membership) {
            $groups[$membership->scope_type->value.':'.$membership->scope_id] = (int) $membership->scope_id;
        }

        $sectionIds = SectionTraineeMembership::query()
            ->whereIn('user_id', $user->identityIds())
            ->where('status', TraineeMembershipStatusEnum::ACTIVE->value)
            ->whereHas('section', fn (Builder $section) => $section
                ->where('status', SportsSectionStatusEnum::ACTIVE->value))
            ->pluck('sports_section_id');
        foreach ($sectionIds as $id) {
            $groups['sports_section:'.$id] = (int) $id;
        }

        return $groups;
    }

    /** @return Builder<ContractMembership> */
    private function activeContractMembers(): Builder
    {
        $now = now();

        return ContractMembership::query()
            ->whereIn('scope_type', [
                ContractMembershipScopeTypeEnum::TEAM->value,
                ContractMembershipScopeTypeEnum::SPORTS_SECTION->value,
            ])
            ->where('invitation_status', TeamInvitationStatusEnum::ACCEPTED->value)
            ->whereHas('contract', fn (Builder $query) => $query
                ->where('family', ContractFamilyEnum::MEMBERSHIP->value)
                ->where('status', ContractStatusEnum::ACTIVE->value)
                ->where(fn (Builder $q) => app(ContractAssurance::class)->constrain($q))
                ->where(fn (Builder $q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', $now))
                ->where(fn (Builder $q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', $now)))
            ->where(function (Builder $query): void {
                $query->where(fn (Builder $q) => $q
                    ->where('scope_type', ContractMembershipScopeTypeEnum::TEAM->value)
                    ->whereIn('scope_id', Team::query()
                        ->where('status', TeamStatusEnum::ACTIVE->value)->select('id')))
                    ->orWhere(fn (Builder $q) => $q
                        ->where('scope_type', ContractMembershipScopeTypeEnum::SPORTS_SECTION->value)
                        ->whereIn('scope_id', SportsSection::query()
                            ->where('status', SportsSectionStatusEnum::ACTIVE->value)->select('id')));
            });
    }
}
