<?php

namespace Tests\Feature\Backoffice;

use App\Filament\Backoffice\Resources\BackofficeUsers\BackofficeUserDeletionActions;
use App\Filament\Backoffice\Resources\BackofficeUsers\BackofficeUserResource;
use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Enums\UserSystemRoleEnum;
use App\Modules\Identity\Domain\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class DeletedUserReadOnlyTest extends TestCase
{
    use RefreshDatabase;

    public function test_confirmed_superadmin_can_view_deleted_summary_but_cannot_edit(): void
    {
        $actor = User::factory()->create([
            'system_role' => UserSystemRoleEnum::SUPERADMIN,
            'status' => UserStatusEnum::CONFIRMED,
        ]);
        $target = User::factory()->create(['username' => 'soft_deleted_view_fixture']);
        $target->createProfile(['first_name' => 'Тест']);
        $target->delete();

        $this->actingAs($actor);
        Filament::setCurrentPanel(Filament::getPanel('backoffice'));

        $this->assertTrue(BackofficeUserDeletionActions::canViewDeleted($target));
        $this->assertFalse(BackofficeUserResource::canEdit($target));
        $this->assertContains($target->id, BackofficeUserResource::getEloquentQuery()->pluck('id')->all());

        $html = view('filament.backoffice.deleted-user-summary', [
            'target' => $target->load('profile'),
        ])->render();
        $this->assertStringContainsString('soft_deleted_view_fixture', $html);
        $this->assertStringContainsString('Тест', $html);
        $this->assertStringNotContainsString('wire:model', $html);
        $this->assertStringNotContainsString('mountAction', $html);
        $this->assertStringNotContainsString($target->password ?? 'never-present-password', $html);

        $this->get(BackofficeUserResource::getUrl('edit', ['record' => $target]))
            ->assertForbidden();
    }

    public function test_deleted_summary_is_not_available_to_other_roles_or_for_active_users(): void
    {
        $target = User::factory()->create();
        $target->delete();
        foreach ([UserSystemRoleEnum::ADMIN, UserSystemRoleEnum::MANAGER, UserSystemRoleEnum::USER] as $role) {
            $actor = User::factory()->create([
                'system_role' => $role,
                'status' => UserStatusEnum::CONFIRMED,
            ]);
            $this->actingAs($actor);
            $this->assertFalse(BackofficeUserDeletionActions::canViewDeleted($target));
            $this->assertNotContains($target->id, BackofficeUserResource::getEloquentQuery()->pluck('id')->all());
        }

        $super = User::factory()->create([
            'system_role' => UserSystemRoleEnum::SUPERADMIN,
            'status' => UserStatusEnum::CONFIRMED,
        ]);
        $this->actingAs($super);
        $this->assertFalse(BackofficeUserDeletionActions::canViewDeleted(User::factory()->create()));
        $super->forceFill(['status' => UserStatusEnum::UNCONFIRMED])->save();
        $this->actingAs($super->fresh());
        $this->assertFalse(BackofficeUserDeletionActions::canViewDeleted($target));
    }
}
