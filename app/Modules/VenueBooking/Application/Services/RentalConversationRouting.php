<?php

namespace App\Modules\VenueBooking\Application\Services;

use App\Modules\Contract\Domain\Enums\ContractMembershipScopeTypeEnum as Scope;
use App\Modules\Identity\Domain\Enums\UserSystemRoleEnum as Role;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Venue\Application\Services\PublicVenueRepresentatives;
use App\Modules\Venue\Application\Services\VenueMembershipAccess;
use App\Modules\Venue\Domain\Enums\VenuePermissionEnum as Permission;
use App\Modules\Venue\Domain\Models\Venue;
use App\Modules\Venue\Domain\Models\VenueCourt;
use App\Modules\VenueBooking\Domain\Exceptions\VenueBookingTransitionException;

/**
 * Internal routing plan for NEW rental conversations, not a financial snapshot
 * or an authorization decision. No messages, contacts or notifications here.
 * Persist under the venue lock when the chain storage is introduced.
 */
final readonly class RentalConversationRouting
{
    public function __construct(
        private PublicVenueRepresentatives $assignments,
        private VenueMembershipAccess $memberships,
        private VenueBookingBackofficeAccess $backoffice,
    ) {}

    /** @return array{nodes: list<array{role:string,user_ids:list<int>}>, edges:list<array{from:string,to:string}>, ready:bool} */
    public function plan(Venue $venue, ?VenueCourt $court, User $requester, bool $inquiry = false): array
    {
        $requester = $requester->canonical();
        if ((! $this->eligible($requester) && ! ($inquiry && app(RentalInquiryCustomerAccess::class)->allows($requester))) || ($court !== null
            && ((int) $court->venue_id !== (int) $venue->id || $court->trashed()))) {
            throw new VenueBookingTransitionException('Недоступный участник или зал аренды.', 'RENTAL_ROUTING_INVALID');
        }

        $customerId = (int) $requester->id;
        $agentId = null;
        $managerId = null;
        foreach ($this->assignments->routingAssignments($venue) as $entry) {
            $id = (int) $entry['user']->id;
            if ($id === $customerId) {
                continue;
            }
            if (in_array('Агент', $entry['roles'], true)) {
                $agentId = $id;
            }
            if (in_array('Закреплённый менеджер MSKBA', $entry['roles'], true)) {
                $managerId = $id;
            }
        }

        // A person who is both assigned agent and portal manager does not
        // get a conversation with themselves. Commission stays independent.
        if ($agentId === $managerId) {
            $agentId = null;
        }

        $candidates = $court === null
            ? $this->memberships->allowedUserIdsForVenue($venue, Permission::VIEW_BOOKING_REQUESTS)
            : $this->memberships->allowedUserIdsForCourt($court, Permission::VIEW_BOOKING_REQUESTS);
        $representatives = [];
        foreach (User::query()->whereIn('id', $candidates)->get() as $candidate) {
            $user = $candidate->canonical();
            $id = (int) $user->id;
            if (! $this->eligible($user) || in_array($id, [$customerId, $agentId, $managerId], true)) {
                continue;
            }
            // An agent-only membership does not create a venue-side endpoint.
            // Verify effective membership instead of relying on the bulk ID query.
            $hasVenueRole = $this->memberships->activeVenueMembershipsFor($user)->contains(
                fn ($membership): bool => $membership->access_level !== 'agent'
                    && (($membership->scope_type === Scope::VENUE && (int) $membership->scope_id === (int) $venue->id)
                        || ($court !== null && $membership->scope_type === Scope::VENUE_COURT && (int) $membership->scope_id === (int) $court->id))
                    && $membership->contract?->permissions?->contains(fn ($grant) => $grant->permission === Permission::VIEW_BOOKING_REQUESTS->value),
            );
            if ($hasVenueRole) {
                $representatives[$id] = $id;
            }
        }
        sort($representatives, SORT_NUMERIC);

        $portal = [];
        if ($managerId !== null) {
            $portal[] = $managerId;
        } else {
            // No implicit global access for a user with only a staff label.
            // Explicit rental-management authority is required for the fallback.
            foreach (User::query()->whereNull('canonical_user_id')->whereIn('system_role', [
                Role::MANAGER->value, Role::ADMIN->value, Role::SUPERADMIN->value,
            ])->orderBy('id')->get() as $user) {
                $id = (int) $user->id;
                if ($this->eligible($user) && ! in_array($id, [$customerId, $agentId, ...$representatives], true)
                    && $this->backoffice->canManage($user)) {
                    $portal[] = $id;
                }
            }
        }

        $nodes = [['role' => 'customer', 'user_ids' => [$customerId]]];
        if ($agentId !== null) {
            $nodes[] = ['role' => 'agent', 'user_ids' => [$agentId]];
        }
        $nodes[] = ['role' => 'portal', 'user_ids' => $portal];
        if ($representatives !== []) {
            $nodes[] = ['role' => 'venue', 'user_ids' => array_values($representatives)];
        }

        $edges = [];
        for ($i = 1; $i < count($nodes); $i++) {
            $edges[] = ['from' => $nodes[$i - 1]['role'], 'to' => $nodes[$i]['role']];
        }

        // Retain the portal node even if nobody is eligible. A later caller
        // must not bypass MSKBA or publish a thread to an empty recipient group.
        return ['nodes' => $nodes, 'edges' => $edges, 'ready' => $portal !== []];
    }

    /** Claims are private customer-to-MSKBA moderation, not venue/agent negotiations. */
    public function planExternalClaim(User $requester): array
    {
        $requester = $requester->canonical();
        if (! $this->eligible($requester)) {
            throw new VenueBookingTransitionException('Недоступный участник аренды.', 'RENTAL_ROUTING_INVALID');
        }
        $portal = [];
        foreach (User::query()->whereNull('canonical_user_id')->whereIn('system_role', [
            Role::MANAGER->value, Role::ADMIN->value, Role::SUPERADMIN->value, Role::MODERATOR->value,
        ])->orderBy('id')->get() as $user) {
            if ($user->id !== $requester->id && $this->eligible($user) && $this->backoffice->canManage($user)) {
                $portal[] = (int) $user->id;
            }
        }

        return [
            'nodes' => [['role' => 'customer', 'user_ids' => [(int) $requester->id]], ['role' => 'portal', 'user_ids' => $portal]],
            'edges' => [['from' => 'customer', 'to' => 'portal']],
            'ready' => $portal !== [],
        ];
    }

    /** Prefer the assigned MSKBA manager only if they already have the required live authority. */
    public function initialExternalClaim(Venue $venue, User $customer): array
    {
        $plan = $this->planExternalClaim($customer);
        foreach ($this->assignments->routingAssignments($venue) as $entry) {
            $id = (int) $entry['user']->id;
            if (in_array('Закреплённый менеджер MSKBA', $entry['roles'], true)
                && in_array($id, $plan['nodes'][1]['user_ids'], true)) {
                $plan['nodes'][1]['user_ids'] = [$id];
                break;
            }
        }
        return $plan;
    }

    private function eligible(User $user): bool
    {
        return $user->canonical_user_id === null && $user->isConfirmed()
            && ! $user->isBlocked() && ! $user->trashed() && ! $user->isAnonymized();
    }
}
