<?php

namespace Tests\Feature\Backoffice;

use App\Filament\Backoffice\Resources\BackofficeUsers\Pages\EditBackofficeUser;
use App\Modules\Identity\Application\Services\UserPrivacyAccessService;
use App\Modules\Identity\Application\UseCases\AdminUpdateUserPrivacySettingHandler;
use App\Modules\Identity\Domain\Enums\UserPrivacySettingTypeEnum as Type;
use App\Modules\Identity\Domain\Enums\UserPrivacyVisibilityEnum as Visibility;
use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Enums\UserSystemRoleEnum;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Identity\Domain\Models\UserConsent;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

final class BackofficeUserPrivacyUpdateTest extends TestCase
{
    use RefreshDatabase;

    private function person(UserSystemRoleEnum $role = UserSystemRoleEnum::USER): User
    {
        $user = User::factory()->create(['status' => UserStatusEnum::CONFIRMED, 'system_role' => $role]);
        $user->createProfile([]);

        return $user;
    }

    public function test_admin_updates_selected_users_without_changing_consent_or_onboarding(): void
    {
        $actor = $this->person(UserSystemRoleEnum::SUPERADMIN);
        $target = $this->person();
        $allowed = $this->person();
        $target->forceFill(['personal_data_distribution_required_at' => now(), 'personal_data_distribution_setup_completed_at' => null])->save();
        $handler = app(AdminUpdateUserPrivacySettingHandler::class);
        $snapshot = $handler->snapshot($actor, $target, Type::MESSAGES);
        $consents = $target->consents()->count();

        $this->assertTrue($handler->handle($actor, $target, Type::MESSAGES, Visibility::SELECTED_USERS, [$allowed->id], 'Запрос пользователя на изменение доступа', $snapshot['version']));
        $this->assertSame([$allowed->id], $handler->snapshot($actor, $target, Type::MESSAGES)['allowed_user_ids']);
        $this->assertNull($target->fresh()->personal_data_distribution_setup_completed_at);
        $this->assertSame($consents, $target->consents()->count());
        $this->assertDatabaseHas('audit_logs', ['auditable_id' => $target->id, 'event' => 'admin_user_privacy_changed']);
        $this->assertDatabaseMissing('user_notification_settings', ['user_id' => $target->id]);

        $this->expectException(ValidationException::class);
        $handler->handle($actor, $target, Type::MESSAGES, Visibility::NOBODY, [], 'Попытка устаревшего сохранения', $snapshot['version']);
    }

    public function test_admin_saves_privacy_without_consent_but_public_access_requires_a_separate_basis(): void
    {
        $actor = $this->person(UserSystemRoleEnum::SUPERADMIN);
        $target = $this->person();
        $target->forceFill(['personal_data_distribution_required_at' => now(), 'personal_data_distribution_setup_completed_at' => now()])->save();
        $handler = app(AdminUpdateUserPrivacySettingHandler::class);
        $privacy = app(UserPrivacyAccessService::class);
        $snapshot = $handler->snapshot($actor, $target, Type::CONTACTS);

        $this->assertTrue($handler->handle($actor, $target, Type::CONTACTS, Visibility::EVERYONE, [], 'Сохранение настройки доступа', $snapshot['version']));
        $this->assertFalse($privacy->allows($target, null, Type::CONTACTS));
        $snapshot = $handler->snapshot($actor, $target, Type::CONTACTS);
        $this->assertTrue($handler->handle($actor, $target, Type::CONTACTS, Visibility::EVERYONE, [], 'Проверено самостоятельное основание тестового доступа', $snapshot['version'], true));
        $this->assertTrue($privacy->allows($target, null, Type::CONTACTS));
        $this->assertFalse(app(\App\Modules\Identity\Application\Services\PersonalDataDistributionConsentService::class)->allows($target, Type::CONTACTS));
        $this->assertDatabaseMissing('user_consents', ['user_id' => $target->id, 'type' => UserConsent::TYPE_PERSONAL_DATA_DISTRIBUTION]);
        $this->assertDatabaseHas('audit_logs', ['auditable_id' => $target->id, 'event' => 'admin_user_privacy_changed']);
        $this->assertTrue($handler->snapshot($actor, $target, Type::CONTACTS)['admin_public_access']);

        $handler->handle($actor, $target, Type::CONTACTS, Visibility::EVERYONE, [], 'Отзыв административного основания', $handler->snapshot($actor, $target, Type::CONTACTS)['version']);
        $this->assertFalse($privacy->allows($target, null, Type::CONTACTS));
    }

    public function test_user_can_close_administrative_public_access_without_fabricating_consent(): void
    {
        $actor = $this->person(UserSystemRoleEnum::SUPERADMIN);
        $target = $this->person();
        $target->forceFill(['personal_data_distribution_required_at' => now(), 'personal_data_distribution_setup_completed_at' => now()])->save();
        foreach (Type::distributionTypes() as $type) {
            $target->privacySettings()->updateOrCreate(['type' => $type->value], ['visibility' => Visibility::NOBODY]);
        }
        $handler = app(AdminUpdateUserPrivacySettingHandler::class);
        $handler->handle($actor, $target, Type::CONTACTS, Visibility::EVERYONE, [], 'Проверено самостоятельное основание тестового доступа', $handler->snapshot($actor, $target, Type::CONTACTS)['version'], true);
        $self = app(\App\Modules\Identity\Application\UseCases\UpdateUserPrivacySettingsHandler::class);
        $self->handle($target, ['messages' => ['visibility' => 'everyone'], 'contacts' => ['visibility' => 'everyone']], null, null);
        $this->assertTrue($handler->snapshot($actor, $target, Type::CONTACTS)['admin_public_access']);
        $this->assertDatabaseMissing('user_consents', ['user_id' => $target->id, 'type' => UserConsent::TYPE_PERSONAL_DATA_DISTRIBUTION]);
        $self->handle($target, ['contacts' => ['visibility' => 'nobody']], null, null);
        $this->assertFalse($handler->snapshot($actor, $target, Type::CONTACTS)['admin_public_access']);
        $this->assertFalse(app(UserPrivacyAccessService::class)->allows($target, null, Type::CONTACTS));
        $this->assertDatabaseMissing('user_consents', ['user_id' => $target->id, 'type' => UserConsent::TYPE_PERSONAL_DATA_DISTRIBUTION]);
    }

    public function test_current_user_consent_permits_public_setting_without_replacing_consent(): void
    {
        $actor = $this->person(UserSystemRoleEnum::SUPERADMIN);
        $target = $this->person();
        $target->forceFill(['personal_data_distribution_required_at' => now(), 'personal_data_distribution_setup_completed_at' => now()])->save();
        $consent = $target->consents()->create([
            'type' => UserConsent::TYPE_PERSONAL_DATA_DISTRIBUTION,
            'document_version' => (string) config('legal.personal_data_distribution_consent_version'),
            'accepted_at' => now(),
            'source' => 'web',
            'payload' => ['allowed_types' => [Type::CONTACTS->value]],
        ]);
        $handler = app(AdminUpdateUserPrivacySettingHandler::class);
        $snapshot = $handler->snapshot($actor, $target, Type::CONTACTS);

        $this->assertTrue($handler->handle($actor, $target, Type::CONTACTS, Visibility::EVERYONE, [], 'Согласованное открытие контактов', $snapshot['version']));
        $this->assertTrue(app(UserPrivacyAccessService::class)->allows($target->fresh(), null, Type::CONTACTS));
        $this->assertSame(1, $target->consents()->where('type', UserConsent::TYPE_PERSONAL_DATA_DISTRIBUTION)->count());
        $this->assertNull($consent->fresh()->revoked_at);
    }

    public function test_unsupported_mode_and_self_allowlist_are_rejected(): void
    {
        $actor = $this->person(UserSystemRoleEnum::SUPERADMIN);
        $target = $this->person();
        $handler = app(AdminUpdateUserPrivacySettingHandler::class);
        foreach ([[Visibility::MY_CONNECTIONS, []], [Visibility::SELECTED_USERS, [$target->id]], [Visibility::SELECTED_USERS, []]] as [$mode, $ids]) {
            $snapshot = $handler->snapshot($actor, $target, Type::CONTACTS);
            try {
                $handler->handle($actor, $target, Type::CONTACTS, $mode, $ids, 'Проверка допустимых настроек', $snapshot['version']);
                $this->fail('Invalid privacy setting accepted.');
            } catch (ValidationException) {
                $this->assertSame($snapshot, $handler->snapshot($actor, $target, Type::CONTACTS));
            }
        }
    }

    public function test_unprivileged_actor_cannot_update_another_account(): void
    {
        $actor = $this->person();
        $target = $this->person();
        $this->expectException(AuthorizationException::class);
        app(AdminUpdateUserPrivacySettingHandler::class)->handle($actor, $target, Type::MESSAGES, Visibility::EVERYONE, [], 'Попытка изменить чужие настройки', str_repeat('0', 64));
    }

    public function test_filament_can_save_a_single_setting_with_reason(): void
    {
        $actor = $this->person(UserSystemRoleEnum::SUPERADMIN);
        $target = $this->person();
        $this->actingAs($actor);
        Filament::setCurrentPanel(Filament::getPanel('backoffice'));

        Livewire::test(EditBackofficeUser::class, ['record' => $target->getRouteKey()])
            ->callAction('editPrivacySetting', data: [
                'visibility' => Visibility::MY_CONNECTIONS->value,
                'allowed_user_ids' => [],
                'reason' => 'Согласовано с владельцем аккаунта',
            ], arguments: ['type' => Type::MESSAGES->value])
            ->assertHasNoActionErrors()
            ->assertNotified('Настройка сохранена');

        $this->assertSame(Visibility::MY_CONNECTIONS, $target->privacySettings()->where('type', Type::MESSAGES->value)->firstOrFail()->visibility);
    }
}
