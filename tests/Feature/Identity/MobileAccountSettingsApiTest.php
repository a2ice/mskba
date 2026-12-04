<?php

namespace Tests\Feature\Identity;

use App\Modules\Identity\Domain\Enums\UserPrivacySettingTypeEnum as Type;
use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Identity\Domain\Models\UserNotificationSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class MobileAccountSettingsApiTest extends TestCase
{
    use RefreshDatabase;

    private function account(array $scopes = ['privacy:read', 'privacy:write', 'password:write', 'avatars:read', 'avatars:write']): User
    {
        $this->app['auth']->forgetGuards();
        $user = User::factory()->create(['status' => UserStatusEnum::UNCONFIRMED, 'password' => 'OldPass1!', 'is_temporary_password' => true]);
        $user->profile()->firstOrCreate([]);
        $this->withToken($user->createToken('mobile-settings-test', $scopes)->plainTextToken);

        return $user;
    }

    public function test_privacy_partial_update_preserves_other_settings_and_notification_preferences(): void
    {
        $user = $this->account();
        $user->forceFill(['personal_data_distribution_required_at' => null])->save();
        $user->privacySettings()->create(['type' => Type::PROFILE, 'visibility' => 'nobody']);
        UserNotificationSetting::query()->updateOrCreate(['user_id' => $user->id], ['messenger_notifications' => 'none', 'email_notifications' => 'none']);
        $this->getJson('/api/v1/me/privacy')->assertOk()->assertJsonCount(count(Type::cases()), 'data.privacy')
            ->assertJsonPath('data.privacy.profile.visibility', 'nobody');
        $this->app['auth']->forgetGuards();
        $this->patchJson('/api/v1/me/privacy', ['privacy' => ['messages' => ['visibility' => 'my_connections']]])
            ->assertOk()->assertJsonPath('data.privacy.messages.visibility', 'my_connections')->assertJsonPath('data.privacy.profile.visibility', 'nobody');
        $this->assertDatabaseHas('user_notification_settings', ['user_id' => $user->id, 'messenger_notifications' => 'none', 'email_notifications' => 'none']);
        $this->app['auth']->forgetGuards();
        $this->patchJson('/api/v1/me/privacy', ['privacy' => ['profile' => ['visibility' => 'my_connections']]])->assertUnprocessable();
        $this->app['auth']->forgetGuards();
        $this->patchJson('/api/v1/me/privacy', ['privacy' => ['unknown' => ['visibility' => 'everyone']]])->assertUnprocessable();
    }

    public function test_selected_users_and_search_follow_existing_privacy_rules(): void
    {
        $user = $this->account();
        $user->forceFill(['personal_data_distribution_required_at' => null])->save();
        $visible = User::factory()->create(['username' => 'mobileprivacyvisible', 'status' => UserStatusEnum::UNCONFIRMED]);
        $hidden = User::factory()->create(['username' => 'mobileprivacyhidden', 'status' => UserStatusEnum::UNCONFIRMED]);
        $visible->forceFill(['personal_data_distribution_required_at' => null])->save();
        $hidden->forceFill(['personal_data_distribution_required_at' => null])->save();
        $hidden->privacySettings()->create(['type' => Type::DISCOVERABILITY, 'visibility' => 'nobody']);
        $this->getJson('/api/v1/me/privacy/users?query=mobileprivacy')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $visible->id);
        $this->app['auth']->forgetGuards();
        $this->patchJson('/api/v1/me/privacy', ['privacy' => ['messages' => ['visibility' => 'selected_users', 'allowed_user_ids' => [$visible->id]]]])
            ->assertOk()->assertJsonPath('data.privacy.messages.allowed_user_ids.0', $visible->id);
        $this->app['auth']->forgetGuards();
        $this->patchJson('/api/v1/me/privacy', ['privacy' => ['messages' => ['visibility' => 'nobody']]])
            ->assertOk()->assertJsonCount(0, 'data.privacy.messages.allowed_user_ids');
    }

    public function test_initial_privacy_setup_cannot_be_bypassed_and_requires_consent_for_public_data(): void
    {
        $user = $this->account();
        $user->forceFill(['personal_data_distribution_required_at' => now(), 'personal_data_distribution_setup_completed_at' => null])->save();
        $this->getJson('/api/v1/me/privacy')->assertOk()->assertJsonPath('data.distribution_consent.requires_setup', true);
        $this->app['auth']->forgetGuards();
        $this->patchJson('/api/v1/me/privacy', ['privacy' => ['messages' => ['visibility' => 'nobody']]])->assertUnprocessable();
        $privacy = collect(Type::cases())->mapWithKeys(fn (Type $type): array => [$type->value => ['visibility' => $type === Type::PROFILE ? 'everyone' : 'nobody']])->all();
        $this->app['auth']->forgetGuards();
        $this->patchJson('/api/v1/me/privacy', ['privacy' => $privacy])->assertUnprocessable();
        $this->assertNull($user->refresh()->personal_data_distribution_setup_completed_at);
        $this->app['auth']->forgetGuards();
        $this->patchJson('/api/v1/me/privacy', ['privacy' => $privacy, 'distribution_consent' => true, 'distribution_consent_version' => 'wrong-version'])->assertUnprocessable();
        $this->app['auth']->forgetGuards();
        $this->patchJson('/api/v1/me/privacy', ['privacy' => $privacy, 'distribution_consent' => true, 'distribution_consent_version' => (string) config('legal.personal_data_distribution_consent_version')])
            ->assertOk()->assertJsonPath('data.distribution_consent.requires_setup', false)->assertJsonPath('data.distribution_consent.allowed_types.0', 'profile');
    }

    public function test_new_permissions_are_required_and_password_change_checks_current_password(): void
    {
        $this->account(['profile:read']);
        $this->getJson('/api/v1/me/privacy')->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->putJson('/api/v1/me/password', [])->assertForbidden();
        $user = $this->account();
        $this->putJson('/api/v1/me/password', ['current_password' => 'WrongPass1!', 'password' => 'NewPass2!', 'password_confirmation' => 'NewPass2!'])->assertUnprocessable();
        $this->app['auth']->forgetGuards();
        $this->putJson('/api/v1/me/password', ['current_password' => 'OldPass1!', 'password' => 'NewPass2!', 'password_confirmation' => 'NewPass2!'])->assertOk()->assertJsonPath('requires_password_change', false);
        $this->assertTrue(Hash::check('NewPass2!', $user->refresh()->password));
        $this->assertFalse((bool) $user->is_temporary_password);
    }

    public function test_avatar_lifecycle_and_foreign_avatar_protection(): void
    {
        Storage::fake('public');
        $this->account();
        $this->getJson('/api/v1/me/avatars')->assertOk()->assertJsonCount(0, 'data.avatars');
        $this->app['auth']->forgetGuards();
        $id = $this->post('/api/v1/me/avatars', ['avatar' => UploadedFile::fake()->image('first.png')], ['Accept' => 'application/json'])->assertCreated()->json('data.avatars.0.id');
        $this->app['auth']->forgetGuards();
        $this->post('/api/v1/me/avatars', ['avatar' => UploadedFile::fake()->image('second.png')], ['Accept' => 'application/json'])->assertCreated()->assertJsonCount(2, 'data.avatars');
        $this->app['auth']->forgetGuards();
        $this->patchJson("/api/v1/me/avatars/{$id}/active")->assertOk();
        $this->app['auth']->forgetGuards();
        $originalToken = $this->defaultHeaders['Authorization'];
        $this->account();
        $this->patchJson("/api/v1/me/avatars/{$id}/active")->assertNotFound();
        $this->app['auth']->forgetGuards();
        $this->deleteJson("/api/v1/me/avatars/{$id}")->assertNotFound();
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', $originalToken)->deleteJson("/api/v1/me/avatars/{$id}")->assertOk()->assertJsonCount(1, 'data.avatars');
    }
}
