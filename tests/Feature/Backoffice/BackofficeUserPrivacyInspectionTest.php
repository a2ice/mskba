<?php

namespace Tests\Feature\Backoffice;

use App\Filament\Backoffice\Resources\BackofficeUsers\Pages\EditBackofficeUser;
use App\Modules\Identity\Domain\Enums\UserPrivacySettingTypeEnum;
use App\Modules\Identity\Domain\Enums\UserPrivacyVisibilityEnum;
use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Enums\UserSystemRoleEnum;
use App\Modules\Identity\Domain\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

final class BackofficeUserPrivacyInspectionTest extends TestCase
{
    use RefreshDatabase;

    private function person(UserSystemRoleEnum $role): User
    {
        $user = User::factory()->create(['status' => UserStatusEnum::CONFIRMED, 'system_role' => $role]);
        $user->createProfile([]);

        return $user;
    }

    public function test_editor_shows_saved_privacy_and_defaults_without_mutating_consent(): void
    {
        $admin = $this->person(UserSystemRoleEnum::SUPERADMIN);
        $target = $this->person(UserSystemRoleEnum::USER);
        $allowed = $this->person(UserSystemRoleEnum::USER);
        $setting = $target->privacySettings()->create([
            'type' => UserPrivacySettingTypeEnum::MESSAGES,
            'visibility' => UserPrivacyVisibilityEnum::SELECTED_USERS,
        ]);
        $setting->allowedUsers()->attach($allowed->id);
        $before = $target->fresh()->personal_data_distribution_setup_completed_at;
        $consentCount = $target->consents()->count();

        $this->actingAs($admin);
        Filament::setCurrentPanel(Filament::getPanel('backoffice'));
        Livewire::test(EditBackofficeUser::class, ['record' => $target->getRouteKey()])
            ->assertSee('Настройки приватности');

        $this->view('filament.backoffice.user-privacy-settings', ['editedUser' => $target])
            ->assertSee(UserPrivacySettingTypeEnum::MESSAGES->label())
            ->assertSee(UserPrivacyVisibilityEnum::SELECTED_USERS->label())
            ->assertSee($allowed->username)
            ->assertSee('По умолчанию');

        $this->assertSame(1, $target->privacySettings()->count());
        $this->assertSame($consentCount, $target->consents()->count());
        $this->assertEquals($before, $target->fresh()->personal_data_distribution_setup_completed_at);
    }

    public function test_unprivileged_user_cannot_inspect_another_users_allowlist(): void
    {
        $viewer = $this->person(UserSystemRoleEnum::USER);
        $target = $this->person(UserSystemRoleEnum::USER);

        $this->actingAs($viewer);
        $this->view('filament.backoffice.user-privacy-settings', ['editedUser' => $target])
            ->assertDontSee('Настройки приватности');
    }
}
