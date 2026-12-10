<?php

namespace Tests\Feature\Identity;

use App\Modules\Contract\Domain\Enums\ContractFamilyEnum;
use App\Modules\Contract\Domain\Enums\ContractMembershipScopeTypeEnum;
use App\Modules\Contract\Domain\Enums\ContractStatusEnum;
use App\Modules\Contract\Domain\Models\Contract;
use App\Modules\Contract\Domain\Models\ContractMembership;
use App\Modules\Identity\Application\Services\UserPrivacyAccessService;
use App\Modules\Identity\Domain\Enums\UserPrivacySettingTypeEnum;
use App\Modules\Identity\Domain\Enums\UserPrivacyVisibilityEnum;
use App\Modules\Identity\Domain\Enums\UserParticipationRoleAssignerEnum;
use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\SportsSection\Domain\Enums\SportsSectionStatusEnum;
use App\Modules\SportsSection\Domain\Enums\TraineeMembershipStatusEnum;
use App\Modules\SportsSection\Domain\Models\SportsSection;
use App\Modules\Team\Domain\Enums\TeamInvitationStatusEnum;
use App\Modules\Team\Domain\Models\Team;
use App\Presentation\Theming\ThemeResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\View;
use Tests\TestCase;

final class MyConnectionsPrivacyTest extends TestCase
{
    use RefreshDatabase;

    private string $previousTheme;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousTheme = config('themes.active');
        config()->set('themes.active', 'mskba_app');
        app()->forgetInstance(ThemeResolver::class);
        View::replaceNamespace('theme', resource_path('themes/mskba_app/views'));
    }

    protected function tearDown(): void
    {
        config()->set('themes.active', $this->previousTheme);
        View::replaceNamespace('theme', resource_path('themes/'.$this->previousTheme.'/views'));
        app()->forgetInstance(ThemeResolver::class);
        parent::tearDown();
    }

    public function test_onboarding_persists_my_connections_for_both_interaction_settings(): void
    {
        $user = User::factory()->create([
            'personal_data_distribution_required_at' => now(),
        ]);

        $this->actingAs($user)->get(route('account.privacy.distribution'))
            ->assertOk()->assertSee('value="my_connections"', false);

        $this->put(route('account.privacy.distribution.update'), [
            'action' => 'save',
            'privacy_hierarchy' => '1',
            'public' => ['profile' => '1'],
            'distribution_consent' => '1',
            'privacy_options' => [
                'discoverability' => 'everyone',
                'messages' => 'my_connections',
                'group_invitations' => 'my_connections',
            ],
        ])->assertRedirect(route('account'))->assertSessionHasNoErrors();

        foreach (['messages', 'group_invitations'] as $type) {
            $this->assertDatabaseHas('user_privacy_settings', [
                'user_id' => $user->id,
                'type' => $type,
                'visibility' => 'my_connections',
            ]);
        }
    }

    public function test_onboarding_preserves_my_connections_when_search_is_closed(): void
    {
        $user = User::factory()->create([
            'personal_data_distribution_required_at' => now(),
        ]);

        $this->actingAs($user)->put(route('account.privacy.distribution.update'), [
            'action' => 'save',
            'privacy_hierarchy' => '1',
            'public' => ['profile' => '1'],
            'distribution_consent' => '1',
            'privacy_options' => [
                'discoverability' => 'nobody',
                'messages' => 'my_connections',
                'group_invitations' => 'my_connections',
            ],
        ])->assertRedirect(route('account'));

        foreach (['messages', 'group_invitations'] as $type) {
            $this->assertDatabaseHas('user_privacy_settings', [
                'user_id' => $user->id,
                'type' => $type,
                'visibility' => 'my_connections',
            ]);
        }
    }

    public function test_accepted_team_connections_control_messages_and_invitation_search_and_store(): void
    {
        // Team invitation responses use the standard theme's partial templates.
        config()->set('themes.active', $this->previousTheme);
        app()->forgetInstance(ThemeResolver::class);
        View::replaceNamespace('theme', resource_path('themes/'.$this->previousTheme.'/views'));

        $sender = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
        $recipient = User::factory()->create([
            'username' => 'connected_recipient',
            'status' => UserStatusEnum::CONFIRMED,
        ]);
        $outsider = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
        $recipient->privacySettings()->create([
            'type' => UserPrivacySettingTypeEnum::MESSAGES,
            'visibility' => UserPrivacyVisibilityEnum::MY_CONNECTIONS,
        ]);
        $recipient->privacySettings()->create([
            'type' => UserPrivacySettingTypeEnum::GROUP_INVITATIONS,
            'visibility' => UserPrivacyVisibilityEnum::MY_CONNECTIONS,
        ]);

        $sharedTeam = $this->createTeam($sender, 'Связи: первая команда');
        $otherTeam = $this->createTeam($sender, 'Связи: новая команда');
        $membership = $this->membership($recipient, 'team', $sharedTeam->id, 'pending');

        $this->actingAs($sender)->getJson(route('account.notifications.direct.access', $recipient))
            ->assertOk()->assertJsonPath('can_message', false);
        $this->getJson(route('teams.invitations.search', [
            'team' => $otherTeam->routeIdentifier(), 'q' => 'connected_recipient',
        ]))->assertOk()->assertJsonMissing(['id' => $recipient->id]);
        $this->postJson(route('teams.invitations.store', $otherTeam->routeIdentifier()), [
            'user_id' => $recipient->id, 'member_type' => 'player',
        ])->assertUnprocessable();

        $membership->update(['invitation_status' => TeamInvitationStatusEnum::ACCEPTED]);
        $access = app(UserPrivacyAccessService::class);
        $this->assertTrue($access->allows($recipient, $sender, UserPrivacySettingTypeEnum::MESSAGES));
        $this->assertFalse($access->allows($recipient, $outsider, UserPrivacySettingTypeEnum::MESSAGES));
        $this->getJson(route('account.notifications.direct.access', $recipient))
            ->assertOk()->assertJsonPath('can_message', true);
        $this->postJson(route('account.notifications.direct.send', $recipient), [
            'body' => 'Привет, коллега!',
        ])->assertCreated();
        $this->getJson(route('teams.invitations.search', [
            'team' => $otherTeam->routeIdentifier(), 'q' => 'connected_recipient',
        ]))->assertOk()->assertJsonFragment(['id' => $recipient->id]);
        $this->postJson(route('teams.invitations.store', $otherTeam->routeIdentifier()), [
            'user_id' => $recipient->id, 'member_type' => 'player',
        ])->assertCreated();

        $sharedTeam->update(['status' => 'archived']);
        $this->assertFalse($access->allows($recipient, $sender, UserPrivacySettingTypeEnum::GROUP_INVITATIONS));
        $sharedTeam->update(['status' => 'active']);
        $this->assertTrue($access->allows($recipient, $sender, UserPrivacySettingTypeEnum::GROUP_INVITATIONS));

        $membership->contract->update(['status' => ContractStatusEnum::INACTIVE]);
        $this->assertFalse($access->allows($recipient, $sender, UserPrivacySettingTypeEnum::GROUP_INVITATIONS));
        $this->assertTrue($access->allows($recipient, $sender, UserPrivacySettingTypeEnum::MESSAGES) === false);
        $this->getJson(route('teams.invitations.search', [
            'team' => $this->createTeam($sender, 'Связи: третья команда')->routeIdentifier(),
            'q' => 'connected_recipient',
        ]))->assertOk()->assertJsonMissing(['id' => $recipient->id]);
    }

    public function test_section_trainees_and_coaches_are_mutual_connections_only_while_active(): void
    {
        $coach = User::factory()->create();
        $player = User::factory()->create();
        $otherPlayer = User::factory()->create();
        $stranger = User::factory()->create();
        $section = SportsSection::factory()->create(['status' => SportsSectionStatusEnum::ACTIVE]);
        $coachMembership = $this->membership($coach, 'sports_section', $section->id, 'accepted');
        $first = $section->traineeMemberships()->create([
            'user_id' => $player->id,
            'status' => TraineeMembershipStatusEnum::ACTIVE,
            'joined_at' => now(),
        ]);
        $section->traineeMemberships()->create([
            'user_id' => $otherPlayer->id,
            'status' => TraineeMembershipStatusEnum::ACTIVE,
            'joined_at' => now(),
        ]);

        $access = app(UserPrivacyAccessService::class);
        foreach ([$coach, $player, $otherPlayer] as $recipient) {
            $recipient->privacySettings()->create([
                'type' => UserPrivacySettingTypeEnum::GROUP_INVITATIONS,
                'visibility' => UserPrivacyVisibilityEnum::MY_CONNECTIONS,
            ]);
        }

        $this->assertTrue($access->allows($coach, $player, UserPrivacySettingTypeEnum::GROUP_INVITATIONS));
        $this->assertTrue($access->allows($player, $coach, UserPrivacySettingTypeEnum::GROUP_INVITATIONS));
        $this->assertTrue($access->allows($player, $otherPlayer, UserPrivacySettingTypeEnum::GROUP_INVITATIONS));
        $this->assertFalse($access->allows($player, $stranger, UserPrivacySettingTypeEnum::GROUP_INVITATIONS));

        $section->update(['status' => SportsSectionStatusEnum::ARCHIVED]);
        $this->assertFalse($access->allows($player, $coach, UserPrivacySettingTypeEnum::GROUP_INVITATIONS));
        $section->update(['status' => SportsSectionStatusEnum::ACTIVE]);
        $this->assertTrue($access->allows($player, $coach, UserPrivacySettingTypeEnum::GROUP_INVITATIONS));

        $first->update(['status' => TraineeMembershipStatusEnum::INACTIVE, 'left_at' => now()]);
        $this->assertFalse($access->allows($player, $coach, UserPrivacySettingTypeEnum::GROUP_INVITATIONS));
        $this->assertFalse($access->allows($player, $otherPlayer, UserPrivacySettingTypeEnum::GROUP_INVITATIONS));
        $coachMembership->contract->update(['expires_at' => now()->subMinute()]);
        $this->assertFalse($access->allows($coach, $otherPlayer, UserPrivacySettingTypeEnum::GROUP_INVITATIONS));
    }

    public function test_directed_trust_privacy_matches_inverse_candidate_search_and_native_message_access(): void
    {
        $owner = User::factory()->create(['status' => UserStatusEnum::CONFIRMED, 'username' => 'trust_owner_fixture']);
        $peer = User::factory()->create(['status' => UserStatusEnum::CONFIRMED, 'username' => 'trust_peer_fixture']);
        $outsider = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
        foreach ([$owner, $peer] as $user) {
            foreach ([UserPrivacySettingTypeEnum::MESSAGES, UserPrivacySettingTypeEnum::GROUP_INVITATIONS] as $type) {
                $user->privacySettings()->updateOrCreate(['type' => $type->value], [
                    'visibility' => UserPrivacyVisibilityEnum::MY_CONNECTIONS->value,
                ]);
            }
        }
        \App\Modules\Identity\Domain\Models\UserTrustConnection::query()->create([
            'owner_user_id' => $owner->id, 'trusted_user_id' => $peer->id,
        ]);
        $access = app(UserPrivacyAccessService::class);
        $connections = app(\App\Modules\Identity\Application\Services\UserConnectionAccessService::class);
        $search = app(\App\Modules\Identity\Application\Services\SearchDiscoverableUsers::class);
        $messages = UserPrivacySettingTypeEnum::MESSAGES;
        $groups = UserPrivacySettingTypeEnum::GROUP_INVITATIONS;

        $this->assertFalse($access->allows($owner, $peer, $messages));
        $this->assertSame([], $connections->connectedCanonicalIds($peer));
        config()->set('features.invitations.directed_trust_privacy', true);
        $this->assertTrue($access->allows($owner, $peer, $messages));
        $this->assertTrue($access->allows($owner, $peer, $groups));
        $this->assertFalse($access->allows($peer, $owner, $messages));
        $this->assertFalse($access->allows($owner, $outsider, $groups));
        $this->assertSame([$owner->id], $connections->connectedCanonicalIds($peer));
        $this->assertSame([], $connections->connectedCanonicalIds($owner));
        $this->assertSame([$owner->id], $search->handle($peer, 'trust_owner_fixture',
            requiredAccess: $groups)->pluck('id')->all());
        $this->assertNotNull($search->findVisibleById($peer, $owner->id, $groups));
        $this->assertNull($search->findVisibleById($owner, $peer->id, $groups));
        $this->actingAs($peer)->getJson(route('account.notifications.direct.access', $owner))
            ->assertOk()->assertJsonPath('can_message', true);
        $this->actingAs($owner)->getJson(route('account.notifications.direct.access', $peer))
            ->assertOk()->assertJsonPath('can_message', false);

        // A directed edge does not override private profile/contact settings.
        $owner->privacySettings()->updateOrCreate(['type' => UserPrivacySettingTypeEnum::CONTACTS->value], [
            'visibility' => UserPrivacyVisibilityEnum::NOBODY->value,
        ]);
        $this->assertFalse($access->allows($owner, $peer, UserPrivacySettingTypeEnum::CONTACTS));

        app(\App\Modules\Identity\Application\Services\UserTrustConnectionLifecycle::class)->remove($owner, $peer);
        $this->assertFalse($access->allows($owner, $peer, $messages));
        $this->assertSame([], $connections->connectedCanonicalIds($peer));
        $this->assertNull($search->findVisibleById($peer, $owner->id, $groups));
        $this->actingAs($peer)->getJson(route('account.notifications.direct.access', $owner))
            ->assertOk()->assertJsonPath('can_message', false);
    }

    public function test_shared_group_stays_independent_but_personal_block_overrides_all_interaction_modes(): void
    {
        config()->set('features.invitations.directed_trust_privacy', true);
        $owner = User::factory()->create(['status' => UserStatusEnum::CONFIRMED, 'username' => 'group_trust_owner']);
        $peer = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
        $team = $this->createTeam($owner, 'Группа для проверки связей');
        $this->membership($peer, 'team', $team->id, 'accepted');
        $groups = UserPrivacySettingTypeEnum::GROUP_INVITATIONS;
        $messages = UserPrivacySettingTypeEnum::MESSAGES;
        $owner->privacySettings()->updateOrCreate(['type' => $groups->value], [
            'visibility' => UserPrivacyVisibilityEnum::MY_CONNECTIONS->value,
        ]);
        $owner->privacySettings()->updateOrCreate(['type' => $messages->value], [
            'visibility' => UserPrivacyVisibilityEnum::EVERYONE->value,
        ]);
        $edge = \App\Modules\Identity\Domain\Models\UserTrustConnection::query()->create([
            'owner_user_id' => $owner->id, 'trusted_user_id' => $peer->id,
            'removed_at' => now(),
        ]);
        $access = app(UserPrivacyAccessService::class);
        $connections = app(\App\Modules\Identity\Application\Services\UserConnectionAccessService::class);
        $search = app(\App\Modules\Identity\Application\Services\SearchDiscoverableUsers::class);
        $blocks = app(\App\Modules\Notification\Application\Services\DirectMessageBlockService::class);

        $this->assertTrue($access->allows($owner, $peer, $groups));
        $this->assertContains($owner->id, $connections->connectedCanonicalIds($peer));
        $this->assertNotNull($search->findVisibleById($peer, $owner->id, $groups));
        $blocks->update($peer, $owner, true);
        $this->assertFalse($access->allows($owner, $peer, $groups));
        $this->assertFalse($access->allows($owner, $peer, $messages));
        $this->assertNotContains($owner->id, $connections->connectedCanonicalIds($peer));
        $this->assertNull($search->findVisibleById($peer, $owner->id, $groups));
        $this->assertNull($search->findVisibleById($peer, $owner->id, $messages));
        $this->assertTrue($search->handle($peer, 'group_trust_owner',
            requiredAccess: $groups, alternateRequiredAccess: fn ($query) => $query->whereRaw('1 = 1'))->isEmpty());
        $blocks->update($peer, $owner, false);
        $this->assertNotNull($edge->fresh()->removed_at);
        $this->assertTrue($access->allows($owner, $peer, $groups));
        $team->update(['status' => 'archived']);
        $this->assertFalse($access->allows($owner, $peer, $groups));
        $this->assertNull($search->findVisibleById($peer, $owner->id, $groups));
    }

    private function createTeam(User $owner, string $name): Team
    {
        $this->actingAs($owner)->post(route('teams.store'), [
            'name' => $name,
            'creator_sport_roles' => [],
        ])->assertRedirect()->assertSessionHasNoErrors();

        return Team::query()->where('name', $name)->firstOrFail();
    }

    private function membership(User $user, string $scopeType, int $scopeId, string $invitationStatus): ContractMembership
    {
        $contract = Contract::query()->create([
            'family' => ContractFamilyEnum::MEMBERSHIP,
            'name' => 'Подтверждение участия',
            'status' => ContractStatusEnum::ACTIVE,
            'verification_requirement' => 'none',
            'assigner' => UserParticipationRoleAssignerEnum::USER,
        ]);

        return $contract->membership()->create([
            'scope_type' => ContractMembershipScopeTypeEnum::from($scopeType),
            'scope_id' => $scopeId,
            'user_id' => $user->id,
            'access_level' => 'player',
            'sport_roles' => [],
            'invitation_status' => TeamInvitationStatusEnum::from($invitationStatus),
        ]);
    }
}
