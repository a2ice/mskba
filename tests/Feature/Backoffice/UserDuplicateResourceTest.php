<?php

namespace Tests\Feature\Backoffice;

use App\Filament\Backoffice\Resources\BackofficeUsers\Pages\EditBackofficeUser;
use App\Filament\Backoffice\Resources\UserDuplicates\Pages\ListUserDuplicates;
use App\Filament\Backoffice\Resources\UserDuplicates\UserDuplicateResource;
use App\Modules\Identity\Application\Services\UserDuplicateDetector;
use App\Modules\Identity\Application\UseCases\ResolveUserDuplicateHandler;
use App\Modules\Identity\Domain\Enums\UserDuplicateEvidenceTypeEnum;
use App\Modules\Identity\Domain\Enums\UserDuplicateStatusEnum as Status;
use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Enums\UserSystemRoleEnum as Role;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Identity\Domain\Models\UserDuplicate;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

final class UserDuplicateResourceTest extends TestCase
{
    use RefreshDatabase;

    private function actor(Role $role = Role::SUPERADMIN, UserStatusEnum $status = UserStatusEnum::CONFIRMED): User
    {
        $actor = User::factory()->create(['system_role' => $role, 'status' => $status]);
        $this->actingAs($actor);
        Filament::setCurrentPanel(Filament::getPanel('backoffice'));

        return $actor;
    }

    private function pair(Role $role = Role::USER): array
    {
        $first = User::factory()->create(['username' => 'primary_fixture', 'password' => 'FixtureSecret#123', 'system_role' => $role, 'status' => UserStatusEnum::CONFIRMED]);
        $second = User::factory()->create(['username' => 'alias_fixture']);
        $candidate = app(UserDuplicateDetector::class)->observeEvidence($first, $second, UserDuplicateEvidenceTypeEnum::MANUAL, 'test-pair');

        return [$first, $second, $candidate];
    }

    public function test_list_and_comparison_only_for_confirmed_superadmin(): void
    {
        $this->actor();
        [$first, $second, $candidate] = $this->pair();
        $this->assertSame('1', UserDuplicateResource::getNavigationBadge());
        $component = Livewire::test(ListUserDuplicates::class)
            ->assertCanSeeTableRecords([$candidate])
            ->mountTableAction('compare', $candidate);
        $action = $component->instance()->getMountedAction();
        $this->assertNotNull($action);
        $html = $action->getModalContent()->render();
        foreach (['primary_fixture', 'alias_fixture', 'Подтверждённые контакты', 'Ручная проверка'] as $value) {
            $this->assertStringContainsString($value, $html);
        }
        $this->assertStringNotContainsString($first->password, $html);
        foreach ([Role::ADMIN, Role::USER] as $role) {
            $this->actor($role);
            $this->assertFalse(UserDuplicateResource::canViewAny());
            $this->assertNull(UserDuplicateResource::getNavigationBadge());
            $this->assertSame(0, UserDuplicateResource::getEloquentQuery()->count());
            $this->get(UserDuplicateResource::getUrl('index'))->assertForbidden();
        }
        $this->actor(Role::SUPERADMIN, UserStatusEnum::UNCONFIRMED);
        $this->assertFalse(UserDuplicateResource::canViewAny());
    }

    public function test_merge_requires_explicit_confirmation_and_preserves_canonical_identity(): void
    {
        $actor = $this->actor();
        [$first, $second, $candidate] = $this->pair();
        Livewire::test(ListUserDuplicates::class)
            ->callTableAction('merge', $candidate, data: ['canonical_user_id' => $first->id, 'confirm_merge' => false])
            ->assertHasTableActionErrors(['confirm_merge']);
        $this->assertNull($second->fresh()->canonical_user_id);
        $this->assertSame(Status::PENDING, $candidate->fresh()->status);
        $this->assertDatabaseHas('audit_logs', ['auditable_type' => UserDuplicate::class, 'auditable_id' => $candidate->id, 'event' => 'merge_failed']);

        Livewire::test(ListUserDuplicates::class)
            ->callTableAction('merge', $candidate, data: ['canonical_user_id' => $first->id, 'confirm_merge' => true])
            ->assertHasNoTableActionErrors();
        $this->assertSame($first->id, $second->fresh()->canonical_user_id);
        $this->assertSame(Status::MERGED, $candidate->fresh()->status);
        $this->assertSame($actor->id, $candidate->fresh()->resolved_by);
    }

    public function test_elevated_merge_requires_second_confirmation(): void
    {
        $this->actor();
        [$first, $second, $candidate] = $this->pair(Role::ADMIN);
        Livewire::test(ListUserDuplicates::class)
            ->callTableAction('merge', $candidate, data: ['canonical_user_id' => $first->id, 'confirm_merge' => true, 'confirm_privileged' => false])
            ->assertHasTableActionErrors(['confirm_privileged']);
        $this->assertNull($second->fresh()->canonical_user_id);
        Livewire::test(ListUserDuplicates::class)
            ->callTableAction('merge', $candidate, data: ['canonical_user_id' => $first->id, 'confirm_merge' => true, 'confirm_privileged' => true])
            ->assertHasNoTableActionErrors();
        $this->assertSame($first->id, $second->fresh()->canonical_user_id);
    }

    public function test_reject_records_reason_without_linking_accounts(): void
    {
        $actor = $this->actor();
        [$first, $second, $candidate] = $this->pair();
        Livewire::test(ListUserDuplicates::class)
            ->callTableAction('reject', $candidate, data: ['reason' => 'Разные владельцы аккаунтов'])
            ->assertHasNoTableActionErrors();
        $this->assertSame(Status::REJECTED, $candidate->fresh()->status);
        $this->assertSame('Разные владельцы аккаунтов', $candidate->fresh()->metadata['resolution_reason']);
        $this->assertSame($actor->id, $candidate->fresh()->resolved_by);
        $this->assertNull($second->fresh()->canonical_user_id);
    }

    public function test_protected_accounts_and_inactive_evidence_cannot_be_merged(): void
    {
        $this->actor();
        [$first, $second, $candidate] = $this->pair(Role::SYSTEM);
        $this->assertFalse(UserDuplicateResource::mergeAvailable($candidate));
        $first->forceFill(['system_role' => Role::USER])->save();
        $candidate->evidence()->update(['is_active' => false]);
        $this->assertFalse(UserDuplicateResource::mergeAvailable($candidate->fresh()));
    }

    public function test_locked_role_requires_privileged_confirmation(): void
    {
        $actor = $this->actor();
        [$first, $second, $candidate] = $this->pair();
        $first->forceFill(['system_role' => Role::ADMIN])->save();

        try {
            app(ResolveUserDuplicateHandler::class)->merge(
                candidate: $candidate, canonicalUserId: $first->id, resolvedBy: $actor, privilegedConfirmed: false,
            );
            $this->fail('Merge accepted an unconfirmed elevated account.');
        } catch (\InvalidArgumentException $exception) {
            $this->assertStringContainsString('расширенными правами', $exception->getMessage());
        }
        $this->assertNull($second->fresh()->canonical_user_id);
    }

    public function test_scan_only_updates_candidates_and_user_card_shows_related_accounts(): void
    {
        $this->actor();
        [$first, $second, $candidate] = $this->pair();
        Livewire::test(ListUserDuplicates::class)
            ->callAction('scan', data: ['user_id' => $first->id])
            ->assertHasNoFormErrors();
        $this->assertNull($second->fresh()->canonical_user_id);
        $this->assertSame(Status::PENDING, $candidate->fresh()->status);

        $component = Livewire::test(EditBackofficeUser::class,
            ['record' => $first->getRouteKey()])
            ->mountAction('userIdentities');
        $action = $component->instance()->getMountedAction();
        $this->assertNotNull($action);
        $html = $action->getModalContent()->render();
        $this->assertStringContainsString('primary_fixture', $html);
        $this->assertStringContainsString('Кандидатов на проверке: 1', $html);
        $this->assertStringContainsString('/backoffice/user-duplicates', $html);
    }

    public function test_protected_merge_page_is_available_only_to_primary_superadmin(): void
    {
        $other = $this->actor();
        [$primary, $source, $candidate] = $this->pair(Role::SUPERADMIN);
        $primary->forceFill(['is_temporary_password' => false])->save();
        $url = UserDuplicateResource::getUrl('privileged-merge', ['record' => $candidate]);
        $this->assertNull(UserDuplicateResource::privilegedPrimaryId($candidate));
        $this->get($url)->assertForbidden();

        // Switch to a new login session, not the previous reviewer's password hash.
        $this->app['session']->flush();
        $this->actingAs($primary);
        $this->assertSame($primary->id, UserDuplicateResource::privilegedPrimaryId($candidate));
        $this->get($url)->assertOk()->assertSee('primary_fixture')->assertSee('alias_fixture')
            ->assertDontSee($primary->password);
        $this->assertSame(Status::PENDING, $candidate->fresh()->status);
    }

    public function test_protected_merge_requires_current_credential_and_cannot_reverse_direction(): void
    {
        $this->actor();
        [$primary, $source, $candidate] = $this->pair(Role::SUPERADMIN);
        $primary->forceFill(['is_temporary_password' => false])->save();
        foreach ([$source->id, $primary->id] as $direction) {
            try {
                app(ResolveUserDuplicateHandler::class)->merge(
                    candidate: $candidate, canonicalUserId: $direction, resolvedBy: $primary,
                    privilegedConfirmed: true,
                );
                $this->fail('Protected merge must reject an incomplete confirmation.');
            } catch (\InvalidArgumentException) {
                $this->assertNull($source->fresh()->canonical_user_id);
                $this->assertNull($primary->fresh()->canonical_user_id);
                $this->assertSame(Status::PENDING, $candidate->fresh()->status);
            }
        }
    }

    public function test_confirmed_superadmin_can_complete_own_protected_merge(): void
    {
        [$primary, $source, $candidate] = $this->pair(Role::SUPERADMIN);
        $primary->forceFill(['is_temporary_password' => false])->save();
        $contact = $source->contacts()->create([
            'type' => 'email', 'value' => 'candidate@example.test', 'verified_at' => now(),
        ]);
        $this->actingAs($primary);
        Filament::setCurrentPanel(null);
        $this->post(route('backoffice.user-duplicates.privileged-merge', $candidate), [
            'confirm_merge' => '1',
            'current_password' => 'FixtureSecret#123',
        ])->assertRedirect(UserDuplicateResource::getUrl('index', panel: 'backoffice'));
        $this->assertSame(Status::MERGED, $candidate->fresh()->status);
        $this->assertSame($primary->id, $source->fresh()->canonical_user_id);
        $this->assertTrue($source->fresh()->isIdentityAuthenticationRevoked());
        $this->assertSame(Role::SUPERADMIN, $primary->fresh()->system_role);
        $this->assertTrue($primary->fresh()->ownsIdentityContact($contact->fresh()));
        $this->assertTrue($contact->fresh()->hasBeenVerified());
        $this->assertAuthenticatedAs($primary);
    }

    public function test_protected_merge_validation_redirects_without_a_current_panel(): void
    {
        [$primary, $source, $candidate] = $this->pair(Role::SUPERADMIN);
        $primary->forceFill(['is_temporary_password' => false])->save();
        $this->actingAs($primary);
        Filament::setCurrentPanel(null);

        $url = route('backoffice.user-duplicates.privileged-merge', $candidate);
        $returnUrl = UserDuplicateResource::getUrl('privileged-merge', ['record' => $candidate], panel: 'backoffice');

        $this->post($url, ['confirm_merge' => '0'])
            ->assertRedirect($returnUrl)->assertSessionHas('privileged_merge_error');
        $this->post($url, ['confirm_merge' => '1', 'current_password' => 'invalid-fixture'])
            ->assertRedirect($returnUrl)->assertSessionHas('privileged_merge_error');
        $this->assertSame(Status::PENDING, $candidate->fresh()->status);
        $this->assertNull($source->fresh()->canonical_user_id);
    }
}
