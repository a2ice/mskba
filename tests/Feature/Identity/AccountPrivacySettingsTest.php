<?php

namespace Tests\Feature\Identity;

use App\Modules\Identity\Application\Services\UserPrivacyAccessService;
use App\Modules\Identity\Domain\Enums\UserMessengerNotificationPreferenceEnum;
use App\Modules\Identity\Domain\Enums\UserPrivacySettingTypeEnum;
use App\Modules\Identity\Domain\Enums\UserPrivacyVisibilityEnum;
use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Identity\Domain\Models\UserConsent;
use App\Modules\Identity\Domain\Models\UserPrivacySetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class AccountPrivacySettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_settings_page_uses_safe_privacy_and_notification_defaults(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('account.settings'))
            ->assertOk()
            ->assertSee('Настройки приватности и уведомлений')
            ->assertSee('Видимость в поиске')
            ->assertSee('Показывать мои контакты')
            ->assertSee('Кто может писать мне сообщения')
            ->assertSee('Кто может добавлять меня в группы')
            ->assertSee('Уведомления в Telegram')
            ->assertSee('Все уведомления');

        $this->assertSame(
            UserPrivacyVisibilityEnum::EVERYONE,
            UserPrivacySettingTypeEnum::GROUP_INVITATIONS->defaultVisibility(),
        );
        $this->assertDatabaseCount('user_privacy_settings', 0);
        $this->assertDatabaseCount('user_notification_settings', 0);
    }

    public function test_settings_page_contains_integrated_distribution_consent_ui(): void
    {
        $user = User::factory()->create([
            'personal_data_distribution_required_at' => now(),
            'personal_data_distribution_setup_completed_at' => now(),
        ]);

        $this->actingAs($user)
            ->get(route('account.settings'))
            ->assertOk()
            ->assertSee('Публичное распространение персональных данных')
            ->assertSee('отдельного согласия на распространение персональных данных')
            ->assertDontSee('Изменить перечень публичных данных');
    }

    public function test_public_distribution_change_requires_consent_on_settings_page(): void
    {
        $user = User::factory()->create([
            'personal_data_distribution_required_at' => now(),
            'personal_data_distribution_setup_completed_at' => now(),
        ]);
        $payload = $this->privatePayload();
        $payload['privacy'][UserPrivacySettingTypeEnum::CONTACTS->value] = [
            'visibility' => UserPrivacyVisibilityEnum::EVERYONE->value,
        ];

        $this->actingAs($user)
            ->from(route('account.settings'))
            ->put(route('account.settings.privacy.update'), $payload)
            ->assertRedirect(route('account.settings'))
            ->assertSessionHasErrors('distribution_consent');

        $this->assertDatabaseMissing('user_consents', [
            'user_id' => $user->id,
            'type' => UserConsent::TYPE_PERSONAL_DATA_DISTRIBUTION,
        ]);
        $this->assertDatabaseMissing('user_privacy_settings', [
            'user_id' => $user->id,
            'type' => UserPrivacySettingTypeEnum::CONTACTS->value,
            'visibility' => UserPrivacyVisibilityEnum::EVERYONE->value,
        ]);
    }

    public function test_settings_save_updates_privacy_and_distribution_consent_without_losing_selected_users(): void
    {
        $user = User::factory()->create([
            'personal_data_distribution_required_at' => now(),
            'personal_data_distribution_setup_completed_at' => now(),
        ]);
        $allowedUser = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
        $payload = $this->privatePayload();
        $payload['privacy'][UserPrivacySettingTypeEnum::PROFILE->value] = [
            'visibility' => UserPrivacyVisibilityEnum::SELECTED_USERS->value,
            'allowed_user_ids' => [$allowedUser->id],
        ];
        $payload['privacy'][UserPrivacySettingTypeEnum::CONTACTS->value] = [
            'visibility' => UserPrivacyVisibilityEnum::EVERYONE->value,
        ];
        $payload['distribution_consent'] = '1';

        $this->actingAs($user)
            ->put(route('account.settings.privacy.update'), $payload)
            ->assertRedirect(route('account.settings'))
            ->assertSessionHasNoErrors();

        $consent = $user->consents()
            ->where('type', UserConsent::TYPE_PERSONAL_DATA_DISTRIBUTION)
            ->whereNull('revoked_at')
            ->sole();

        $this->assertSame('public_data_settings', $consent->source);
        $this->assertSame([UserPrivacySettingTypeEnum::CONTACTS->value], $consent->payload['allowed_types']);
        $this->assertDatabaseHas('user_privacy_settings', [
            'user_id' => $user->id,
            'type' => UserPrivacySettingTypeEnum::PROFILE->value,
            'visibility' => UserPrivacyVisibilityEnum::SELECTED_USERS->value,
        ]);
        $profileSetting = UserPrivacySetting::query()
            ->where('user_id', $user->id)
            ->where('type', UserPrivacySettingTypeEnum::PROFILE->value)
            ->sole();
        $this->assertDatabaseHas('user_privacy_setting_allowed_users', [
            'privacy_setting_id' => $profileSetting->id,
            'allowed_user_id' => $allowedUser->id,
        ]);
    }

    public function test_closing_last_public_category_revokes_consent_without_new_acceptance(): void
    {
        $user = User::factory()->create([
            'personal_data_distribution_required_at' => now(),
        ]);

        $this->actingAs($user)
            ->put(route('account.privacy.distribution.update'), [
                'action' => 'save',
                'public' => [UserPrivacySettingTypeEnum::CONTACTS->value => '1'],
                'distribution_consent' => '1',
            ])
            ->assertRedirect(route('account'));

        $this->actingAs($user)
            ->put(route('account.settings.privacy.update'), $this->privatePayload())
            ->assertRedirect(route('account.settings'))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseMissing('user_consents', [
            'user_id' => $user->id,
            'type' => UserConsent::TYPE_PERSONAL_DATA_DISTRIBUTION,
            'revoked_at' => null,
        ]);
        $this->assertDatabaseHas('user_privacy_settings', [
            'user_id' => $user->id,
            'type' => UserPrivacySettingTypeEnum::CONTACTS->value,
            'visibility' => UserPrivacyVisibilityEnum::NOBODY->value,
        ]);
    }

    public function test_user_can_update_all_privacy_and_notification_settings_atomically(): void
    {
        $user = User::factory()->create();
        $allowedUser = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);

        $response = $this->actingAs($user)->put(route('account.settings.privacy.update'), [
            'privacy' => [
                UserPrivacySettingTypeEnum::DISCOVERABILITY->value => [
                    'visibility' => UserPrivacyVisibilityEnum::SELECTED_USERS->value,
                    'allowed_user_ids' => [$allowedUser->getKey()],
                ],
                UserPrivacySettingTypeEnum::CONTACTS->value => [
                    'visibility' => UserPrivacyVisibilityEnum::NOBODY->value,
                ],
                UserPrivacySettingTypeEnum::MESSAGES->value => [
                    'visibility' => UserPrivacyVisibilityEnum::EVERYONE->value,
                ],
                UserPrivacySettingTypeEnum::GROUP_INVITATIONS->value => [
                    'visibility' => UserPrivacyVisibilityEnum::SELECTED_USERS->value,
                    'allowed_user_ids' => [$allowedUser->getKey()],
                ],
            ],
            'messenger_notifications' => UserMessengerNotificationPreferenceEnum::REQUESTS_ONLY->value,
        ]);

        $response
            ->assertRedirect(route('account.settings'))
            ->assertSessionHas('status', 'Настройки приватности и уведомлений сохранены.');

        $this->assertDatabaseCount('user_privacy_settings', 4);
        $this->assertDatabaseHas('user_privacy_settings', [
            'user_id' => $user->getKey(),
            'type' => UserPrivacySettingTypeEnum::MESSAGES->value,
            'visibility' => UserPrivacyVisibilityEnum::EVERYONE->value,
        ]);
        $this->assertDatabaseHas('user_notification_settings', [
            'user_id' => $user->getKey(),
            'messenger_notifications' => UserMessengerNotificationPreferenceEnum::REQUESTS_ONLY->value,
        ]);
        $this->assertDatabaseCount('user_privacy_setting_allowed_users', 2);
    }

    public function test_selected_users_mode_requires_a_user_and_rejects_the_account_owner(): void
    {
        $user = User::factory()->create();
        $payload = $this->validPayload();
        $payload['privacy'][UserPrivacySettingTypeEnum::CONTACTS->value] = [
            'visibility' => UserPrivacyVisibilityEnum::SELECTED_USERS->value,
            'allowed_user_ids' => [],
        ];

        $this->actingAs($user)
            ->put(route('account.settings.privacy.update'), $payload)
            ->assertSessionHasErrors('privacy.contacts.allowed_user_ids');

        $payload['privacy'][UserPrivacySettingTypeEnum::CONTACTS->value]['allowed_user_ids'] = [$user->getKey()];

        $this->actingAs($user)
            ->put(route('account.settings.privacy.update'), $payload)
            ->assertSessionHasErrors('privacy.contacts.allowed_user_ids.0');

        $this->assertDatabaseCount('user_privacy_settings', 0);
    }

    public function test_privacy_access_honours_defaults_and_selected_users(): void
    {
        $subject = User::factory()->create();
        $allowedUser = User::factory()->create();
        $otherUser = User::factory()->create();
        $service = app(UserPrivacyAccessService::class);

        $this->assertTrue($service->allows($subject, $otherUser, UserPrivacySettingTypeEnum::DISCOVERABILITY));
        $this->assertTrue($service->allows($subject, $otherUser, UserPrivacySettingTypeEnum::GROUP_INVITATIONS));
        $this->assertFalse($service->allows($subject, $otherUser, UserPrivacySettingTypeEnum::CONTACTS));

        $setting = UserPrivacySetting::query()->create([
            'user_id' => $subject->getKey(),
            'type' => UserPrivacySettingTypeEnum::CONTACTS,
            'visibility' => UserPrivacyVisibilityEnum::SELECTED_USERS,
        ]);
        $setting->allowedUsers()->attach($allowedUser);

        $this->assertTrue($service->allows($subject, $allowedUser, UserPrivacySettingTypeEnum::CONTACTS));
        $this->assertFalse($service->allows($subject, $otherUser, UserPrivacySettingTypeEnum::CONTACTS));
        $this->assertTrue($service->allows($subject, $subject, UserPrivacySettingTypeEnum::CONTACTS));
    }

    public function test_user_search_respects_general_visibility(): void
    {
        $viewer = User::factory()->create();
        $visibleUser = User::factory()->create([
            'username' => 'visible_player',
            'status' => UserStatusEnum::CONFIRMED,
        ]);
        $hiddenUser = User::factory()->create([
            'username' => 'hidden_player',
            'status' => UserStatusEnum::CONFIRMED,
        ]);

        UserPrivacySetting::query()->create([
            'user_id' => $hiddenUser->getKey(),
            'type' => UserPrivacySettingTypeEnum::DISCOVERABILITY,
            'visibility' => UserPrivacyVisibilityEnum::NOBODY,
        ]);

        $this->actingAs($viewer)
            ->getJson(route('account.settings.privacy.users', ['query' => 'player']))
            ->assertOk()
            ->assertJsonFragment(['id' => $visibleUser->getKey()])
            ->assertJsonMissing(['id' => $hiddenUser->getKey()]);
    }

    public function test_app_theme_privacy_page_is_reachable_and_preserves_notification_preferences(): void
    {
        config(['themes.active' => 'mskba_app']);
        $this->app->forgetInstance(\App\Presentation\Theming\ThemeResolver::class);
        \Illuminate\Support\Facades\View::getFinder()->replaceNamespace('theme', resource_path('themes/mskba_app/views'));
        $this->withoutVite();

        $user = User::factory()->create([
            'personal_data_distribution_required_at' => now(),
            'personal_data_distribution_setup_completed_at' => now(),
        ]);
        \App\Modules\Identity\Domain\Models\UserNotificationSetting::query()->create([
            'user_id' => $user->id,
            'messenger_notifications' => UserMessengerNotificationPreferenceEnum::REQUESTS_ONLY,
            'email_notifications' => UserMessengerNotificationPreferenceEnum::REQUESTS_ONLY,
        ]);

        $this->actingAs($user)->get(route('account.settings'))
            ->assertOk()
            ->assertSee(route('account.settings.privacy', [], false));
        $this->get(route('account.settings.privacy'))
            ->assertOk()
            ->assertSee('Кто может писать мне сообщения')
            ->assertSee('Кто может добавлять меня в группы')
            ->assertSee('Видимость в поиске')
            ->assertSee('Публичное распространение персональных данных')
            ->assertSee('data-privacy-save-bar', false)
            ->assertSee('data-distribution-consent-hint', false)
            ->assertSee('data-distribution-legal-open', false);

        $payload = $this->privatePayload();
        unset($payload['messenger_notifications'], $payload['email_notifications'], $payload['privacy']['wallet_transfer_requests']);
        $this->put(route('account.settings.privacy.update'), $payload)
            ->assertRedirect(route('account.settings.privacy'))
            ->assertSessionHasNoErrors();

        $this->get(route('account.settings.privacy'))
            ->assertOk()
            ->assertSee('data-flash-banner-dismiss', false)
            ->assertSee('Закрыть уведомление')
            ->assertSee('Настройки приватности и уведомлений сохранены.');

        $this->assertDatabaseHas('user_notification_settings', [
            'user_id' => $user->id,
            'messenger_notifications' => UserMessengerNotificationPreferenceEnum::REQUESTS_ONLY->value,
            'email_notifications' => UserMessengerNotificationPreferenceEnum::REQUESTS_ONLY->value,
        ]);
        $this->assertDatabaseHas('user_privacy_settings', [
            'user_id' => $user->id,
            'type' => UserPrivacySettingTypeEnum::MESSAGES->value,
            'visibility' => UserPrivacyVisibilityEnum::NOBODY->value,
        ]);
    }

    public function test_narrowing_public_scope_preserves_evidence_and_reopening_requires_consent(): void
    {
        $user = User::factory()->create([
            'personal_data_distribution_required_at' => now(),
        ]);

        $this->actingAs($user)
            ->put(route('account.privacy.distribution.update'), [
                'action' => 'save',
                'public' => ['profile' => '1', 'contacts' => '1'],
                'distribution_consent' => '1',
            ])
            ->assertRedirect(route('account'));

        $original = $user->consents()
            ->where('type', UserConsent::TYPE_PERSONAL_DATA_DISTRIBUTION)
            ->whereNull('revoked_at')
            ->sole();

        $payload = $this->privatePayload();
        $payload['privacy']['profile']['visibility'] = 'everyone';

        $this->put(route('account.settings.privacy.update'), $payload)
            ->assertRedirect(route('account.settings'))
            ->assertSessionHasNoErrors();

        $this->assertNotNull($original->refresh()->revoked_at);
        $narrowed = $user->consents()
            ->where('type', UserConsent::TYPE_PERSONAL_DATA_DISTRIBUTION)
            ->whereNull('revoked_at')
            ->sole();
        $this->assertSame(['profile'], $narrowed->payload['allowed_types']);
        $this->assertSame($original->id, $narrowed->payload['narrowed_from_consent_id']);
        $this->assertSame($original->source, $narrowed->source);
        $this->assertTrue($original->accepted_at->equalTo($narrowed->accepted_at));

        $payload['privacy']['contacts']['visibility'] = 'everyone';
        $this->put(route('account.settings.privacy.update'), $payload)
            ->assertSessionHasErrors('distribution_consent');

        $this->assertNull($narrowed->refresh()->revoked_at);
        $this->assertDatabaseHas('user_privacy_settings', [
            'user_id' => $user->id,
            'type' => 'contacts',
            'visibility' => 'nobody',
        ]);
    }

    public function test_admin_confirmed_scope_requires_personal_confirmation_even_when_unchanged(): void
    {
        $user = User::factory()->create([
            'personal_data_distribution_required_at' => now(),
            'personal_data_distribution_setup_completed_at' => now(),
        ]);

        $payload = $this->privatePayload();
        $payload['privacy']['profile']['visibility'] = 'everyone';
        foreach ($payload['privacy'] as $type => $setting) {
            UserPrivacySetting::query()->create([
                'user_id' => $user->id,
                'type' => $type,
                'visibility' => $setting['visibility'],
            ]);
        }

        $original = $user->consents()->create([
            'type' => UserConsent::TYPE_PERSONAL_DATA_DISTRIBUTION,
            'document_version' => (string) config('legal.personal_data_distribution_consent_version'),
            'accepted_at' => now(),
            'source' => 'admin_confirmed',
            'payload' => ['allowed_types' => ['profile']],
        ]);

        $this->actingAs($user)
            ->put(route('account.settings.privacy.update'), $payload)
            ->assertSessionHasErrors('distribution_consent');

        $this->assertNull($original->refresh()->revoked_at);

        $this->put(route('account.settings.privacy.update'), [
            ...$payload, 'distribution_consent' => '1',
        ])->assertRedirect(route('account.settings'))->assertSessionHasNoErrors();

        $this->assertNotNull($original->refresh()->revoked_at);
        $personal = $user->consents()
            ->where('type', UserConsent::TYPE_PERSONAL_DATA_DISTRIBUTION)
            ->whereNull('revoked_at')
            ->sole();
        $this->assertSame('public_data_settings', $personal->source);
        $this->assertSame(['profile'], $personal->payload['allowed_types']);

        $this->put(route('account.settings.privacy.update'), $payload)
            ->assertRedirect(route('account.settings'))
            ->assertSessionHasNoErrors();
        $this->assertNull($personal->refresh()->revoked_at);
    }

    private function privatePayload(): array
    {
        return [
            'privacy' => collect(UserPrivacySettingTypeEnum::cases())
                ->mapWithKeys(fn (UserPrivacySettingTypeEnum $type): array => [
                    $type->value => ['visibility' => UserPrivacyVisibilityEnum::NOBODY->value],
                ])
                ->all(),
            'messenger_notifications' => UserMessengerNotificationPreferenceEnum::ALL->value,
            'email_notifications' => UserMessengerNotificationPreferenceEnum::ALL->value,
        ];
    }

    private function validPayload(): array
    {
        return [
            'privacy' => collect(UserPrivacySettingTypeEnum::cases())
                ->mapWithKeys(fn (UserPrivacySettingTypeEnum $type): array => [
                    $type->value => ['visibility' => $type->defaultVisibility()->value],
                ])
                ->all(),
            'messenger_notifications' => UserMessengerNotificationPreferenceEnum::ALL->value,
            'email_notifications' => UserMessengerNotificationPreferenceEnum::ALL->value,
        ];
    }
}
