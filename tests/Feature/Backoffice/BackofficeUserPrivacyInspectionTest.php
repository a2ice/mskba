<?php

namespace Tests\Feature\Backoffice;

use App\Filament\Backoffice\Resources\BackofficeUsers\Pages\EditBackofficeUser;
use App\Modules\Identity\Domain\Enums\UserPrivacySettingTypeEnum;
use App\Modules\Identity\Domain\Enums\UserPrivacyVisibilityEnum;
use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Enums\UserSystemRoleEnum;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Identity\Domain\Models\UserConsent;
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
        $previous = $target->consents()->create([
            'type' => UserConsent::TYPE_PERSONAL_DATA_DISTRIBUTION,
            'source' => 'public_data_setup',
            'document_version' => 'historical-test-version',
            'accepted_at' => now()->subDays(2),
            'revoked_at' => now()->subDay(),
        ]);
        $current = $target->consents()->create([
            'type' => UserConsent::TYPE_PERSONAL_DATA_DISTRIBUTION,
            'source' => 'admin_confirmed',
            'document_version' => (string) config('legal.personal_data_distribution_consent_version'),
            'accepted_at' => now()->subDay(),
            'payload' => ['allowed_types' => ['profile'], 'subject' => ['verified_contact' => 'private-evidence@example.test']],
        ]);
        $target->consents()->create([
            'type' => UserConsent::TYPE_PERSONAL_DATA_PROCESSING,
            'source' => 'processing-only-test-source',
            'document_version' => '1',
            'accepted_at' => now(),
        ]);
        $consentCount = $target->consents()->count();

        $this->actingAs($admin);
        Filament::setCurrentPanel(Filament::getPanel('backoffice'));
        Livewire::test(EditBackofficeUser::class, ['record' => $target->getRouteKey()])
            ->assertSee('Настройки приватности');

        $this->view('filament.backoffice.user-privacy-settings', ['editedUser' => $target])
            ->assertSee(UserPrivacySettingTypeEnum::MESSAGES->label())
            ->assertSee(UserPrivacyVisibilityEnum::SELECTED_USERS->label())
            ->assertSee($allowed->username)
            ->assertSee('По умолчанию')
            ->assertSee('Через администратора')
            ->assertSee('historical-test-version')
            ->assertSee('Отозвано')
            ->assertDontSee('processing-only-test-source')
            ->assertDontSee('private-evidence@example.test');

        $this->assertNotNull($previous->refresh()->revoked_at);
        $this->assertNull($current->refresh()->revoked_at);

        $this->assertSame(1, $target->privacySettings()->count());
        $this->assertSame($consentCount, $target->consents()->count());
        $this->assertEquals($before, $target->fresh()->personal_data_distribution_setup_completed_at);
    }

    public function test_unprivileged_user_cannot_inspect_another_users_allowlist(): void
    {
        $viewer = $this->person(UserSystemRoleEnum::USER);
        $target = $this->person(UserSystemRoleEnum::USER);

        $target->consents()->create([
            'type' => UserConsent::TYPE_PERSONAL_DATA_DISTRIBUTION,
            'source' => 'restricted-consent-source',
            'document_version' => 'restricted-consent-version',
            'accepted_at' => now(),
        ]);

        $this->actingAs($viewer);
        $this->view('filament.backoffice.user-privacy-settings', ['editedUser' => $target])
            ->assertDontSee('Настройки приватности')
            ->assertDontSee('restricted-consent-source')
            ->assertDontSee('restricted-consent-version');
    }
}
