<?php

namespace App\Modules\Venue\Application\Services;

use App\Modules\Contract\Domain\Enums\ContractMembershipScopeTypeEnum;
use App\Modules\Contract\Domain\Enums\ContractStatusEnum;
use App\Modules\Identity\Application\Services\PublicUserProfileService;
use App\Modules\Identity\Application\Services\UserPrivacyAccessService;
use App\Modules\Identity\Domain\Enums\UserPrivacySettingTypeEnum as Privacy;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Team\Domain\Enums\TeamInvitationStatusEnum;
use App\Modules\Venue\Domain\Models\Venue;

final readonly class PublicVenueRepresentatives
{
    public function __construct(
        private UserPrivacyAccessService $privacy,
        private PublicUserProfileService $profiles,
        private VenueAssignedManagerService $managers,
    ) {}

    /** Anonymous public projection, independent of the current visitor. */
    public function forVenue(Venue $venue): array
    {
        if (! $venue->isPubliclyVisible() || ! $venue->allowsOperationalChanges()) {
            return [];
        }

        $people = [];
        $policy = $venue->commissionPolicy()->first();
        if ($policy?->selected_agent_id !== null && ! $policy->disable_all_commissions) {
            $agreement = $venue->agentAgreements()->where('status', 'active')->where('active_marker', true)
                ->where('commission_agent_id', $policy->selected_agent_id)
                ->with(['user', 'commissionAgent', 'contract.membership', 'contract.verification'])->first();
            $user = $agreement?->user;
            $contract = $agreement?->contract;
            $membership = $contract?->membership;
            $agent = $agreement?->commissionAgent;
            if ($this->eligible($user) && $agent?->is_active
                && (int) $agent->venue_id === (int) $venue->id && (int) $agent->user_id === (int) $user->id
                && $contract?->status === ContractStatusEnum::ACTIVE
                && ($contract->starts_at === null || $contract->starts_at->lte(now()))
                && ($contract->expires_at === null || $contract->expires_at->gt(now()))
                && $contract->verification?->isValid()
                && $membership?->scope_type === ContractMembershipScopeTypeEnum::VENUE
                && (int) $membership->scope_id === (int) $venue->id
                && (int) $membership->user_id === (int) $user->id
                && $membership->invitation_status === TeamInvitationStatusEnum::ACCEPTED) {
                $people[$user->id] = ['user' => $user, 'roles' => ['Агент']];
            }
        }

        $manager = $this->managers->current($venue)?->user;
        if ($this->eligible($manager)) {
            $people[$manager->id] ??= ['user' => $manager, 'roles' => []];
            $people[$manager->id]['roles'][] = 'Закреплённый менеджер MSKBA';
        }

        return array_values(array_map(function (array $entry): array {
            $user = $entry['user'];
            $public = $this->privacy->allows($user, null, Privacy::PROFILE);
            $user->loadMissing(['profile.activeAvatar', 'telegramAccount', 'vkAccount']);
            // An account login can contain a private email address.
            $nickname = $user->nickname;
            $safeName = $public && filled($nickname) && ! str_contains($nickname, '@');
            $avatar = $public && $this->privacy->allows($user, null, Privacy::AVATAR)
                ? ($user->profile?->avatarUrl() ?: $user->telegramAccount?->photo_url ?: $user->vkAccount?->avatar_url)
                : null;

            return [
                'name' => $safeName ? $nickname : 'Представитель',
                'url' => $safeName ? $this->profiles->url($user) : null,
                'avatar_url' => $avatar ?: $this->profiles->placeholderUrl($user, null),
                'roles' => $entry['roles'],
                'is_portal_manager' => in_array('Закреплённый менеджер MSKBA', $entry['roles'], true),
            ];
        }, $people));
    }

    private function eligible(?User $user): bool
    {
        return $user !== null && $user->canonical_user_id === null
            && $user->isConfirmed() && ! $user->isBlocked() && ! $user->trashed();
    }
}
