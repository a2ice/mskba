<?php

namespace Tests\Feature\Team;

use App\Modules\Contract\Domain\Enums\ContractStatusEnum;
use App\Modules\Identity\Domain\Enums\UserPrivacySettingTypeEnum;
use App\Modules\Identity\Domain\Enums\UserPrivacyVisibilityEnum;
use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Notification\Domain\Enums\UserNotificationStatusEnum;
use App\Modules\Notification\Domain\Models\UserNotification;
use App\Modules\Team\Domain\Enums\TeamInvitationStatusEnum;
use App\Modules\Team\Domain\Models\Team;
use Database\Seeders\GameLifecycleDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class TeamPendingInvitationsTest extends TestCase
{
    use RefreshDatabase;

    public function test_management_always_renders_pending_container_and_ajax_response_contains_card(): void
    {
        $this->seed(GameLifecycleDemoSeeder::class);

        $creator = User::query()
            ->where('username', GameLifecycleDemoSeeder::ORGANIZER_USERNAME)
            ->firstOrFail();
        $candidate = User::factory()->create([
            'username' => 'pending-team-member',
            'status' => UserStatusEnum::CONFIRMED,
        ]);
        $candidate->profile()->create([
            'first_name' => 'Ожидающий',
            'last_name' => 'Игрок',
        ]);
        $this->allowGroupInvitations($candidate);
        $team = Team::query()->where('alias', 'demo-red')->firstOrFail();

        $this->actingAs($creator)
            ->get(route('teams.management', $team->routeIdentifier()))
            ->assertOk()
            ->assertSee('data-team-pending-invitations', false)
            ->assertSee('data-pending-invitations-list', false)
            ->assertSee('Отправленных приглашений пока нет.');

        $response = $this->postJson(route('teams.invitations.store', $team->routeIdentifier()), [
            'user_id' => $candidate->id,
            'member_type' => 'player',
            'permissions' => [],
        ]);

        $response->assertCreated()
            ->assertJsonPath('message', 'Приглашение отправлено.')
            ->assertJsonStructure(['invitation' => ['id', 'html']]);

        $this->assertStringContainsString('data-pending-invitation-id=', $response->json('invitation.html'));
        $this->assertStringContainsString('data-pending-invitation-revoke', $response->json('invitation.html'));
        $this->assertStringContainsString('Ожидающий Игрок', $response->json('invitation.html'));

        $notification = UserNotification::query()
            ->where('user_id', $candidate->id)
            ->where('payload->source', 'team.invitation.created')
            ->firstOrFail();

        $this->actingAs($candidate)
            ->get(route('account.notifications'))
            ->assertOk()
            ->assertSee('Принять')
            ->assertSee('Отклонить')
            ->assertDontSee('Просмотреть приглашение');

        $this->actingAs($creator)->get(route('teams.management', $team->routeIdentifier()))
            ->assertOk()
            ->assertSee('Ожидающий Игрок')
            ->assertSee('@pending-team-member')
            ->assertSee('приглашение ожидает ответа')
            ->assertSee('Отозвать');

        $this->actingAs($candidate)
            ->patchJson(route('teams.invitations.respond', $response->json('invitation.id')), [
                'decision' => 'accept',
            ])->assertOk()->assertJsonPath('message', 'Приглашение принято.');

        $this->assertSame(UserNotificationStatusEnum::READ, $notification->refresh()->status);
    }

    public function test_manager_can_revoke_find_and_reinvite_user_while_stale_acceptance_is_rejected(): void
    {
        $this->seed(GameLifecycleDemoSeeder::class);

        $creator = User::query()
            ->where('username', GameLifecycleDemoSeeder::ORGANIZER_USERNAME)
            ->firstOrFail();
        $candidate = User::factory()->create([
            'username' => 'revoked-team-member',
            'status' => UserStatusEnum::CONFIRMED,
        ]);
        $candidate->profile()->create(['first_name' => 'Отозванный', 'last_name' => 'Игрок']);
        $this->allowGroupInvitations($candidate);
        $team = Team::query()->where('alias', 'demo-red')->firstOrFail();

        $this->actingAs($creator)
            ->postJson(route('teams.invitations.store', $team->routeIdentifier()), [
                'user_id' => $candidate->id,
                'member_type' => 'player',
                'permissions' => [],
            ])
            ->assertCreated();

        $membership = $team->memberships()->where('user_id', $candidate->id)->firstOrFail();

        $this->patchJson(route('teams.invitations.respond', $membership->id), [
            'decision' => 'revoke',
        ])->assertOk()
            ->assertJsonPath('message', 'Приглашение отозвано.')
            ->assertJsonPath('membership_id', $membership->id);

        $this->assertSame(TeamInvitationStatusEnum::REVOKED, $membership->fresh()->invitation_status);
        $this->assertSame(ContractStatusEnum::INACTIVE, $membership->contract->fresh()->status);

        $this->get(route('teams.management', $team->routeIdentifier()))
            ->assertOk()
            ->assertDontSee('Отозванный Игрок');

        $this->actingAs($candidate)
            ->patch(route('teams.invitations.respond', $membership->id), ['decision' => 'accept'])
            ->assertRedirect()
            ->assertSessionHas('error', 'Приглашение было отозвано.');

        $this->assertSame(TeamInvitationStatusEnum::REVOKED, $membership->fresh()->invitation_status);
        $this->assertSame(ContractStatusEnum::INACTIVE, $membership->contract->fresh()->status);

        $this->actingAs($creator)
            ->getJson(route('teams.invitations.search', [
                'team' => $team->routeIdentifier(),
                'q' => 'Отозванный',
            ]))
            ->assertOk()
            ->assertJsonFragment([
                'id' => $candidate->id,
                'username' => 'revoked-team-member',
                'name' => 'Отозванный Игрок',
            ]);

        $this->postJson(route('teams.invitations.store', $team->routeIdentifier()), [
            'user_id' => $candidate->id,
            'member_type' => 'player',
            'permissions' => [],
        ])->assertCreated()
            ->assertJsonPath('invitation.id', $membership->id);

        $this->assertSame(TeamInvitationStatusEnum::PENDING, $membership->fresh()->invitation_status);
        $this->assertSame(ContractStatusEnum::INACTIVE, $membership->contract->fresh()->status);
    }

    public function test_pending_invitation_is_projected_into_common_account_workspace(): void
    {
        config()->set('features.invitations.group_membership_workspace', true);
        $this->seed(GameLifecycleDemoSeeder::class);
        $creator = User::query()->where('username', GameLifecycleDemoSeeder::ORGANIZER_USERNAME)->firstOrFail();
        $candidate = User::factory()->create(['username' => 'workspace-team-member', 'status' => UserStatusEnum::CONFIRMED]);
        $this->allowGroupInvitations($candidate);
        $team = Team::query()->where('alias', 'demo-red')->firstOrFail();

        $response = $this->actingAs($creator)->postJson(route('teams.invitations.store', $team->routeIdentifier()), [
            'user_id' => $candidate->id, 'member_type' => 'player', 'permissions' => [],
        ])->assertCreated();
        $membership = $team->memberships()->whereKey($response->json('invitation.id'))->firstOrFail();
        $name = $membership->contract->name;
        $outgoing = route('account.invitations', ['direction' => 'outgoing', 'type' => 'team', 'status' => 'pending']);
        $incoming = route('account.invitations', ['direction' => 'incoming', 'type' => 'team', 'status' => 'pending']);
        $this->get($outgoing)->assertOk()->assertSee($name)->assertSee(route('teams.management', $team->routeIdentifier()));
        $outsider = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
        $this->actingAs($outsider)->get($incoming)->assertOk()->assertDontSee($name);
        $this->actingAs($candidate)->get($incoming)->assertOk()->assertSee($name)->assertSee(route('teams.show', $team->routeIdentifier()));
        $this->assertSame(TeamInvitationStatusEnum::PENDING, $membership->fresh()->invitation_status);
        $this->patchJson(route('teams.invitations.respond', $membership->id), ['decision' => 'accept'])->assertOk();
        $this->get($incoming)->assertOk()->assertDontSee($name);
        $this->assertSame(TeamInvitationStatusEnum::ACCEPTED, $membership->fresh()->invitation_status);
        $this->assertSame(1, UserNotification::query()->where('user_id', $candidate->id)
            ->where('payload->source', 'team.invitation.created')->count());
    }

    private function allowGroupInvitations(User $user): void
    {
        foreach ([
            UserPrivacySettingTypeEnum::DISCOVERABILITY,
            UserPrivacySettingTypeEnum::GROUP_INVITATIONS,
        ] as $type) {
            $user->privacySettings()->updateOrCreate([
                'type' => $type,
            ], [
                'visibility' => UserPrivacyVisibilityEnum::EVERYONE,
            ]);
        }
    }
}
