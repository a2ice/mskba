<?php

namespace Tests\Feature\VenueBooking;

use App\Modules\Contract\Domain\Enums\VenueMembershipAccessLevelEnum as Membership;
use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Enums\UserSystemRoleEnum as Role;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Venue\Application\Services\VenueAgentAgreementService;
use App\Modules\Venue\Application\Services\VenueAssignedManagerService;
use App\Modules\Venue\Application\UseCases\ManageVenueMembershipHandler;
use App\Modules\Venue\Domain\Enums\VenuePermissionEnum as Permission;
use App\Modules\Venue\Domain\Enums\VenueStatusEnum;
use App\Modules\Venue\Domain\Models\Venue;
use App\Modules\VenueBooking\Application\Services\RentalConversationRouting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class RentalConversationRoutingTest extends TestCase
{
    use RefreshDatabase;

    private function user(Role $role = Role::USER): User
    {
        return User::factory()->withVerifiedContact()->create([
            'status' => UserStatusEnum::CONFIRMED, 'system_role' => $role,
        ]);
    }

    public function test_routing_includes_only_adjacent_roles_and_active_assignments(): void
    {
        config()->set('features.venue_rental.rental_flow', true);
        $venue = Venue::factory()->create(['status' => VenueStatusEnum::CONFIRMED, 'is_published' => true]);
        $customer = $this->user();
        $admin = $this->user(Role::SUPERADMIN);
        $manager = $this->user(Role::MANAGER);
        $agent = $this->user();
        $representative = $this->user();
        $routing = app(RentalConversationRouting::class);
        $managers = app(VenueAssignedManagerService::class);
        $managers->assign($venue, $manager, $admin);
        $customerNode = ['role' => 'customer', 'user_ids' => [$customer->id]];
        $portalNode = ['role' => 'portal', 'user_ids' => [$manager->id]];
        $agentNode = ['role' => 'agent', 'user_ids' => [$agent->id]];
        $venueNode = ['role' => 'venue', 'user_ids' => [$representative->id]];

        $this->assertSame([$customerNode, $portalNode], $routing->plan($venue, null, $customer)['nodes']);

        $agreements = app(VenueAgentAgreementService::class);
        $agreement = $agreements->propose($venue, $agent, $admin, 'percent', '5',
            [Permission::VIEW_BOOKING_REQUESTS], 'Согласованные условия сотрудничества.');
        $this->assertSame([$customerNode, $portalNode], $routing->plan($venue, null, $customer)['nodes']);
        $agreement = $agreements->accept($venue, $agreement, $agent, $agreement->terms_hash);
        $agreement = $agreements->verify($venue, $agreement, $admin, 'Договор №123', 'Проверены условия сотрудничества.');
        $agreement = $agreements->activate($venue, $agreement, $admin);
        $this->assertSame([$customerNode, $agentNode, $portalNode], $routing->plan($venue, null, $customer)['nodes']);

        $memberships = app(ManageVenueMembershipHandler::class);
        $membership = $memberships->grant($venue, $representative, Membership::BOOKING_OPERATOR, $admin);
        $plan = $routing->plan($venue, null, $customer);
        $this->assertTrue($plan['ready']);
        $this->assertSame([$customerNode, $agentNode, $portalNode, $venueNode], $plan['nodes']);
        $this->assertSame([
            ['from' => 'customer', 'to' => 'agent'],
            ['from' => 'agent', 'to' => 'portal'],
            ['from' => 'portal', 'to' => 'venue'],
        ], $plan['edges']);

        $agreements->deactivate($venue, $agreement, $admin, 'Завершено сотрудничество с агентом.');
        $this->assertSame([$customerNode, $portalNode, $venueNode], $routing->plan($venue, null, $customer)['nodes']);
        $memberships->revoke($venue, $membership, $admin);
        $this->assertSame([$customerNode, $portalNode], $routing->plan($venue, null, $customer)['nodes']);
    }

    public function test_portal_node_is_not_bypassed_without_authorized_staff(): void
    {
        $venue = Venue::factory()->create();
        $customer = $this->user();
        $plan = app(RentalConversationRouting::class)->plan($venue, null, $customer);
        $this->assertFalse($plan['ready']);
        $this->assertSame([
            ['role' => 'customer', 'user_ids' => [$customer->id]],
            ['role' => 'portal', 'user_ids' => []],
        ], $plan['nodes']);
    }
}
