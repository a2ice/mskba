<?php

namespace Tests\Feature\Contract;

use App\Filament\Backoffice\Resources\Contracts\ContractResource;
use App\Filament\Backoffice\Resources\Leagues\BackofficeLeagueEditor;
use App\Modules\Contract\Application\Services\BackofficeContractEditor;
use App\Modules\Contract\Application\Services\EntityContractManager;
use App\Modules\Contract\Domain\Enums\ContractMembershipScopeTypeEnum as Scope;
use App\Modules\Contract\Domain\Models\ContractMembership;
use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Enums\UserSystemRoleEnum;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\League\Domain\Enums\LeaguePermissionEnum;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

final class BackofficeContractManagementTest extends TestCase
{
    use RefreshDatabase;

    private function user(UserSystemRoleEnum $role = UserSystemRoleEnum::USER): User
    {
        return User::factory()->create(['status' => UserStatusEnum::CONFIRMED, 'system_role' => $role]);
    }

    private function office(User $user): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('backoffice'));
    }

    /** @return array{0: User, 1: User, 2: \App\Modules\League\Domain\Models\League} */
    private function leagueFixture(): array
    {
        $admin = $this->user(UserSystemRoleEnum::SUPERADMIN);
        $owner = $this->user();
        $this->office($admin);
        $league = app(BackofficeLeagueEditor::class)->create([
            'name' => 'Лига администрирования контрактов',
            'status' => 'active',
            'owner_user_id' => $owner->id,
        ]);
        $ownerMembership = ContractMembership::query()
            ->where('scope_type', Scope::LEAGUE->value)
            ->where('scope_id', $league->id)
            ->where('access_level', 'owner')->firstOrFail();
        app(EntityContractManager::class)->respond($ownerMembership, $owner, true);
        return [$admin, $owner, $league];
    }

    public function test_backoffice_permissions_are_independent_and_registry_is_available(): void
    {
        [$admin, $owner] = $this->leagueFixture();

        $this->office($owner);
        $this->assertFalse(ContractResource::canViewAny());
        $this->get(ContractResource::getUrl('index'))->assertForbidden();

        $this->office($admin);
        $this->assertTrue(ContractResource::canViewAny());
        $this->get(ContractResource::getUrl('index'))->assertOk();
    }

    public function test_superadmin_can_create_audited_contract_without_owning_entity(): void
    {
        [$admin, $owner, $league] = $this->leagueFixture();
        $recipient = $this->user();
        $editor = app(BackofficeContractEditor::class);
        $manager = app(EntityContractManager::class);
        $this->office($owner);
        $this->assertFalse(ContractResource::canCreate());
        $this->get(ContractResource::getUrl('create'))->assertForbidden();
        $this->office($admin);
        $this->assertTrue(ContractResource::canCreate());
        $this->get(ContractResource::getUrl('create'))->assertOk();

        $contract = $editor->create([
            'scope_type' => Scope::LEAGUE->value,
            'scope_id' => $league->id,
            'user_id' => $recipient->id,
            'name' => 'Редактор от администрации',
            'permissions' => [LeaguePermissionEnum::EDIT->value],
            'change_reason' => 'Назначение по согласованию',
        ]);

        $this->assertSame('pending', $contract->membership->invitation_status->value);
        $this->assertFalse($manager->allows($recipient, Scope::LEAGUE, $league->id, LeaguePermissionEnum::EDIT->value));
        $this->assertDatabaseHas('contract_change_logs', [
            'contract_id' => $contract->id, 'changed_by_user_id' => $admin->id,
            'action' => 'created', 'reason' => 'Назначение по согласованию',
        ]);
        $manager->respond($contract->membership, $recipient, true);
        $this->assertTrue($manager->allows($recipient, Scope::LEAGUE, $league->id, LeaguePermissionEnum::EDIT->value));
    }

    public function test_contract_expiry_notes_and_administrative_revision_are_persisted(): void
    {
        [$admin, $owner, $league] = $this->leagueFixture();
        $recipient = $this->user();
        $date = now()->addDays(10)->startOfMinute()->toDateTimeString();
        $member = app(EntityContractManager::class)->invite(
            Scope::LEAGUE, $league->id, $owner, $recipient, 'Редактор', [LeaguePermissionEnum::EDIT->value],
            $date, 'Назначен на осенний сезон',
        );
        $this->assertNotNull($member->contract->expires_at);
        $this->assertSame('Назначен на осенний сезон', $member->contract->notes);

        $this->office($admin);
        app(BackofficeContractEditor::class)->update($member->contract, [
            'name' => 'Редактор лиги',
            'notes' => 'Ответственный за новости',
            'status' => 'active',
            'expires_at' => now()->addDays(5)->toDateTimeString(),
            'permissions' => [LeaguePermissionEnum::EDIT->value],
            'change_reason' => 'Сокращён срок работы',
        ]);

        $this->assertSame('Редактор лиги', $member->contract->fresh()->name);
        $this->assertDatabaseHas('contract_change_logs', [
            'contract_id' => $member->contract_id,
            'changed_by_user_id' => $admin->id,
            'reason' => 'Сокращён срок работы',
        ]);
    }

    public function test_owner_contract_cannot_be_revoked_through_editor(): void
    {
        [$admin, , $league] = $this->leagueFixture();
        $owner = ContractMembership::query()
            ->where('scope_type', Scope::LEAGUE->value)
            ->where('scope_id', $league->id)
            ->where('access_level', 'owner')->firstOrFail()->contract;

        $this->office($admin);
        $this->expectException(ValidationException::class);
        app(BackofficeContractEditor::class)->update($owner, [
            'name' => $owner->name,
            'status' => 'inactive',
            'change_reason' => 'Попытка отмены без передачи владения',
        ]);
    }

    public function test_extending_an_accepted_contract_requires_new_acceptance(): void
    {
        [$admin, $owner, $league] = $this->leagueFixture();
        $recipient = $this->user();
        $manager = app(EntityContractManager::class);
        $membership = $manager->invite(
            Scope::LEAGUE, $league->id, $owner, $recipient, 'Временный редактор',
            [LeaguePermissionEnum::EDIT->value], now()->addDays(3)->toDateTimeString(),
        );
        $manager->respond($membership, $recipient, true);
        $this->assertTrue($manager->allows($recipient, Scope::LEAGUE, $league->id, LeaguePermissionEnum::EDIT->value));

        $oldExpiry = $membership->contract->expires_at->timestamp;
        $this->office($admin);
        app(BackofficeContractEditor::class)->update($membership->contract, [
            'name' => 'Временный редактор',
            'status' => 'active',
            'expires_at' => now()->addDays(7)->toDateTimeString(),
            'permissions' => [LeaguePermissionEnum::EDIT->value],
            'change_reason' => 'Продление периода сотрудничества',
        ]);

        $contract = $membership->contract->fresh();
        $this->assertSame('accepted', $membership->fresh()->invitation_status->value);
        $this->assertSame($oldExpiry, $contract->expires_at->timestamp);
        $this->assertTrue($manager->allows($recipient, Scope::LEAGUE, $league->id, LeaguePermissionEnum::EDIT->value));
        $proposal = $contract->pendingRevision;
        $this->assertNotNull($proposal);
        app(\App\Modules\Contract\Application\Services\ContractRevisionService::class)
            ->respond($contract->id, $proposal->id, $recipient, true);
        $this->assertSame('accepted', $proposal->fresh()->state);
        $this->assertGreaterThan($oldExpiry, $contract->fresh()->expires_at->timestamp);
        $this->assertTrue($manager->allows($recipient, Scope::LEAGUE, $league->id, LeaguePermissionEnum::EDIT->value));
    }

    public function test_commercial_contract_manager_can_propose_expiry_extension_but_not_expand_grants(): void
    {
        config()->set('features.venue_rental.rental_flow', true);
        $super = $this->user(UserSystemRoleEnum::SUPERADMIN);
        $staff = $this->user(UserSystemRoleEnum::ADMIN);
        $recipient = $this->user();
        $venue = \App\Modules\Venue\Domain\Models\Venue::factory()->create();
        $rights = app(\App\Modules\Identity\Application\Services\BackofficePermissionManager::class);
        $rights->sync($super, $staff, ['backoffice.access', 'backoffice.contract.view', 'backoffice.contract.manage'], true);
        $this->office($super);
        $membership = app(\App\Modules\Venue\Application\UseCases\ManageVenueMembershipHandler::class)->grant(
            $venue, $recipient, \App\Modules\Contract\Domain\Enums\VenueMembershipAccessLevelEnum::BOOKING_OPERATOR, $super,
            [\App\Modules\Venue\Domain\Enums\VenuePermissionEnum::VIEW],
        );
        $contract = $membership->contract;
        $oldExpiry = now()->addDays(3)->startOfMinute();
        $contract->update(['expires_at' => $oldExpiry]);
        $editor = app(BackofficeContractEditor::class);
        $this->office($staff);
        $this->assertTrue($editor->canManage());
        $this->assertFalse($editor->mayEditRights($contract));
        $input = ['name' => $contract->name, 'status' => 'active', 'permissions' => ['view'],
            'expires_at' => now()->addDays(7)->startOfMinute()->toDateTimeString(),
            'change_reason' => 'Продление коммерческого контракта'];
        try {
            $editor->update($contract, array_replace($input, ['permissions' => ['view', \App\Modules\Venue\Domain\Enums\VenuePermissionEnum::VIEW_BOOKING_REQUESTS->value]]));
            $this->fail('A contract manager must not expand commercial grants.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('permissions', $exception->errors());
        }
        $this->assertNull($contract->fresh()->pendingRevision);
        $editor->update($contract, $input);
        $proposal = $contract->fresh()->pendingRevision;
        $this->assertNotNull($proposal);
        $this->assertSame($oldExpiry->timestamp, $contract->fresh()->expires_at->timestamp);
        $url = route('account.contracts.revisions.respond', ['contract' => $contract->id, 'revision' => $proposal->id]);

        // Revoking the proposer's authority before acceptance invalidates the proposal.
        $rights->sync($super, $staff, [], true);
        $this->actingAs($recipient)->post($url, ['decision' => 'accept'])->assertForbidden();
        $this->assertSame('pending', $proposal->fresh()->state);
        $this->assertSame($oldExpiry->timestamp, $contract->fresh()->expires_at->timestamp);
        $rights->sync($super, $staff, ['backoffice.access', 'backoffice.contract.view', 'backoffice.contract.manage'], true);
        $this->actingAs($recipient)->post($url, ['decision' => 'accept'])->assertRedirect();
        $this->assertSame('accepted', $proposal->fresh()->state);
        $this->assertGreaterThan($oldExpiry->timestamp, $contract->fresh()->expires_at->timestamp);
        $this->assertSame(['view'], $contract->permissions()->pluck('permission')->all());
    }

    public function test_venue_banner_expansion_preserves_grant_and_requires_exact_revision(): void
    {
        $admin = $this->user(UserSystemRoleEnum::SUPERADMIN);
        $recipient = $this->user();
        $outsider = $this->user();
        $venue = \App\Modules\Venue\Domain\Models\Venue::factory()->create();
        $this->office($admin);
        $editor = app(BackofficeContractEditor::class);
        $contract = $editor->create([
            'scope_type' => Scope::VENUE->value, 'scope_id' => $venue->id,
            'user_id' => $recipient->id, 'name' => 'Редактор площадки',
            'permissions' => ['edit'], 'change_reason' => 'Первичное назначение редактора',
        ]);
        app(EntityContractManager::class)->respond($contract->membership, $recipient, true);
        $access = app(\App\Modules\Venue\Application\Services\VenueMembershipAccess::class);
        $details = \App\Modules\Venue\Domain\Enums\VenuePermissionEnum::EDIT;
        $banner = \App\Modules\Venue\Domain\Enums\VenuePermissionEnum::EDIT_BANNER;
        $input = ['name' => $contract->name, 'status' => 'active', 'permissions' => [$details->value, $banner->value],
            'change_reason' => 'Дополнительная работа с баннером'];
        $editor->update($contract, $input);
        $proposal = $contract->fresh()->pendingRevision;
        $this->assertSame(2, $proposal->version);
        $this->assertTrue($access->allows($recipient, $venue, $details));
        $this->assertFalse($access->allows($recipient, $venue, $banner));
        $url = route('account.contracts.revisions.respond', ['contract' => $contract->id, 'revision' => $proposal->id]);
        $this->actingAs($outsider)->post($url, ['decision' => 'accept'])->assertForbidden();
        $this->actingAs($recipient)->post($url, ['decision' => 'decline'])->assertRedirect();
        $this->assertSame('declined', $proposal->fresh()->state);
        $this->assertTrue($access->allows($recipient, $venue, $details));
        $this->assertFalse($access->allows($recipient, $venue, $banner));

        $this->office($admin);
        $editor->update($contract, $input);
        $second = $contract->fresh()->pendingRevision;
        $this->assertGreaterThan($proposal->version, $second->version);
        $this->actingAs($recipient)->post(route('account.contracts.revisions.respond', [
            'contract' => $contract->id, 'revision' => $second->id,
        ]), ['decision' => 'accept'])->assertRedirect();
        $this->assertTrue($access->allows($recipient, $venue, $details));
        $this->assertTrue($access->allows($recipient, $venue, $banner));

        $this->office($admin);
        $editor->update($contract, array_replace($input, ['permissions' => [$details->value]]));
        $this->assertFalse($access->allows($recipient, $venue, $banner));
        $this->assertTrue($access->allows($recipient, $venue, $details));
        $editor->update($contract, $input);
        $third = $contract->fresh()->pendingRevision;
        $editor->update($contract, array_replace($input, ['permissions' => []]));
        $this->assertSame('superseded', $third->fresh()->state);
        $this->actingAs($recipient)->post(route('account.contracts.revisions.respond', [
            'contract' => $contract->id, 'revision' => $third->id,
        ]), ['decision' => 'accept'])->assertStatus(409);
        $this->assertFalse($access->allows($recipient, $venue, $details));
        $this->assertFalse($access->allows($recipient, $venue, $banner));
    }

    public function test_delegation_cannot_outlive_the_permissions_of_the_issuer(): void
    {
        [, $owner, $league] = $this->leagueFixture();
        $manager = $this->user();
        $delegate = $this->user();
        $expiry = now()->addDays(3)->startOfMinute();
        $rights = [LeaguePermissionEnum::EDIT->value, LeaguePermissionEnum::MANAGE_CONTRACTS->value];
        $managerMembership = app(EntityContractManager::class)->invite(
            Scope::LEAGUE, $league->id, $owner, $manager, 'Руководитель проекта', $rights,
            $expiry->toDateTimeString(),
        );
        app(EntityContractManager::class)->respond($managerMembership, $manager, true);

        $child = app(EntityContractManager::class)->invite(
            Scope::LEAGUE, $league->id, $manager, $delegate, 'Редактор', [LeaguePermissionEnum::EDIT->value],
        );
        $this->assertSame($expiry->timestamp, $child->contract->expires_at->timestamp);

        $third = $this->user();
        $this->expectException(ValidationException::class);
        app(EntityContractManager::class)->invite(
            Scope::LEAGUE, $league->id, $manager, $third, 'Другой редактор',
            [LeaguePermissionEnum::EDIT->value], now()->addDays(8)->toDateTimeString(),
        );
    }
}
