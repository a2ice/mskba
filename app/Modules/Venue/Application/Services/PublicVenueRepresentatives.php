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
use App\Modules\Venue\Domain\Models\VenueAgentAgreement;
use App\Modules\Venue\Domain\Models\VenueAssignedManager;
use App\Modules\Venue\Domain\Models\VenueCommissionPolicy;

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
        $people = $this->activePeople([$venue])[$venue->id] ?? [];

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

    /** Only presence flags for the catalog. No profile lookup or personal data. */
    public function flagsForVenues(iterable $venues): array
    {
        $flags = [];
        foreach ($this->activePeople($venues) as $venueId => $people) {
            $roles = array_merge(...array_column($people, 'roles'));
            $flags[$venueId] = [
                'agent' => in_array('Агент', $roles, true),
                'manager' => in_array('Закреплённый менеджер MSKBA', $roles, true),
            ];
        }

        return $flags;
    }

    /** Internal assignment candidates only. Never serialize this into a public response or use it as an ACL. */
    public function routingAssignments(Venue $venue): array
    {
        return $this->activePeople([$venue], publicOnly: false)[$venue->id] ?? [];
    }

    /** Share eligibility rules between detail, catalog and routing. */
    private function activePeople(iterable $venues, bool $publicOnly = true): array
    {
        $ids = [];
        foreach ($venues as $venue) {
            if (($publicOnly ? $venue->isPubliclyVisible() : $venue->canonical_venue_id === null) && $venue->allowsOperationalChanges()) {
                $ids[] = $venue->id;
            }
        }
        if ($ids === []) {
            return [];
        }

        $people = [];
        foreach (array_chunk(array_unique($ids), 500) as $batch) {
            // Fee suppression changes settlement, not an active contractual assignment.
            $policies = VenueCommissionPolicy::query()->whereIn('venue_id', $batch)
                ->whereNotNull('selected_agent_id')
                ->pluck('selected_agent_id', 'venue_id');
            if ($policies->isNotEmpty()) {
                $agreements = VenueAgentAgreement::query()->whereIn('venue_id', $policies->keys()->all())
                    ->where('status', 'active')->where('active_marker', true)
                    ->with(['user', 'commissionAgent', 'contract.membership', 'contract.verification'])->get();
                foreach ($agreements as $agreement) {
                    $venueId = (int) $agreement->venue_id;
                    $user = $agreement->user;
                    $contract = $agreement->contract;
                    $membership = $contract?->membership;
                    $agent = $agreement->commissionAgent;
                    if ((int) $agreement->commission_agent_id === (int) $policies->get($venueId)
                        && $this->eligible($user) && $agent?->is_active
                        && (int) $agent->venue_id === $venueId && (int) $agent->user_id === (int) $user->id
                        && $contract?->status === ContractStatusEnum::ACTIVE
                        && ($contract->starts_at === null || $contract->starts_at->lte(now()))
                        && ($contract->expires_at === null || $contract->expires_at->gt(now()))
                        && $contract->verification?->isValid()
                        && $membership?->scope_type === ContractMembershipScopeTypeEnum::VENUE
                        && (int) $membership->scope_id === $venueId
                        && (int) $membership->user_id === (int) $user->id
                        && $membership->invitation_status === TeamInvitationStatusEnum::ACCEPTED) {
                        $people[$venueId][$user->id] = ['user' => $user, 'roles' => ['Агент']];
                    }
                }
            }

            $assignments = VenueAssignedManager::query()->whereIn('venue_id', $batch)
                ->where('active_marker', true)->whereNull('ended_at')->with('user')->get();
            foreach ($assignments as $assignment) {
                $manager = $assignment->user;
                if ($this->managers->eligible($manager)) {
                    $venueId = (int) $assignment->venue_id;
                    $people[$venueId][$manager->id] ??= ['user' => $manager, 'roles' => []];
                    $people[$venueId][$manager->id]['roles'][] = 'Закреплённый менеджер MSKBA';
                }
            }
        }

        return $people;
    }

    private function eligible(?User $user): bool
    {
        return $user !== null && $user->canonical_user_id === null
            && $user->isConfirmed() && ! $user->isBlocked() && ! $user->trashed();
    }
}
