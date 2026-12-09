<?php

namespace Tests\Feature\Identity;

use App\Modules\Contact\Domain\Enums\ContactTypeEnum;
use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class MobileAuthApiTest extends TestCase
{
    use RefreshDatabase;

    private function account(string $username = 'mobile_tester', string $password = 'Secret#pass123'): User
    {
        $user = User::factory()->create([
            'username' => $username,
            'password' => $password,
            // A regular login must not inherit the factory's randomized
            // temporary-password flag (the factory deliberately randomizes it).
            'is_temporary_password' => false,
            'status' => UserStatusEnum::UNCONFIRMED->value,
        ]);
        $user->createProfile(['first_name' => 'Тест', 'last_name' => 'Игрок']);

        return $user;
    }

    private function login(string $login = 'mobile_tester', string $password = 'Secret#pass123'): array
    {
        return $this->postJson(route('api.v1.auth.login'), [
            'login' => $login,
            'password' => $password,
            'device_name' => 'test-ios',
        ])->assertOk()->json();
    }

    public function test_login_issues_a_scoped_expiring_token_and_returns_own_profile(): void
    {
        $user = $this->account();
        $result = $this->login();

        $this->assertSame('Bearer', $result['token_type']);
        $this->assertNotEmpty($result['access_token']);
        $this->assertNotEmpty($result['expires_at']);
        $this->assertFalse($result['requires_password_change']);
        $this->assertSame($user->id, $result['user']['id']);
        $this->assertSame('Тест', $result['user']['profile']['first_name']);

        $stored = $user->tokens()->sole();
        $this->assertSame('mskba-client:test-ios', $stored->name);
        $this->assertSame(['profile:read', 'auth:logout', 'account:delete', 'profile:write', 'contacts:read', 'contacts:write', 'account:confirm', 'privacy:read', 'privacy:write', 'password:write', 'avatars:read', 'avatars:write', 'invitations:read', 'invitations:write'], $stored->abilities);
        $this->assertNotSame($result['access_token'], $stored->token);
        $this->assertNotNull($stored->expires_at);
        $this->assertTrue($stored->expires_at->greaterThan(now()->addDays(29)));

        $this->withToken($result['access_token'])
            ->getJson(route('api.v1.me'))
            ->assertOk()
            ->assertJsonPath('data.id', $user->id)
            ->assertJsonPath('data.profile.first_name', 'Тест')
            ->assertJsonMissingPath('data.password')
            ->assertJsonMissingPath('data.system_role');
    }

    public function test_mobile_and_browser_username_login_ignore_case_and_spaces_but_password_does_not(): void
    {
        $user = $this->account('case_match_user');

        $this->assertSame($user->id, $this->login('  CaSe_MaTcH_UsEr  ')['user']['id']);

        $this->post(route('auth.login'), [
            'login' => 'CASE_MATCH_USER',
            'password' => 'Secret#pass123',
        ])->assertRedirect();
        $this->assertAuthenticatedAs($user);

        $this->postJson(route('api.v1.auth.login'), [
            'login' => 'CASE_MATCH_USER',
            'password' => 'secret#pass123',
        ])->assertUnauthorized();
    }

    public function test_legacy_mixed_case_login_is_supported_without_guessing_when_accounts_collide(): void
    {
        $legacy = $this->account('Legacy_Mixed');
        $this->assertSame($legacy->id, $this->login('legacy_mixed')['user']['id']);

        // Recreate data that predates the namespace guard. Restore the actual
        // migration before verifying login: new collisions must never be accepted.
        $migration = require database_path('migrations/2026_12_09_190000_guard_global_user_identifier_namespace.php');
        $migration->down();
        try {
            $this->account('legacy_mixed', 'Different#pass123');
        } finally {
            $migration->up();
        }

        $this->postJson(route('api.v1.auth.login'), [
            'login' => 'LEGACY_MIXED',
            'password' => 'Secret#pass123',
        ])->assertUnauthorized();
    }

    public function test_missing_or_invalid_token_is_unauthorized(): void
    {
        $this->getJson(route('api.v1.me'))->assertUnauthorized();
        $this->withToken('garbage')->getJson(route('api.v1.me'))->assertUnauthorized();
        $this->postJson(route('api.v1.auth.logout'))->assertUnauthorized();
    }

    public function test_bad_credentials_and_bad_request_validation(): void
    {
        $this->account();

        $this->postJson(route('api.v1.auth.login'), [
            'login' => 'mobile_tester', 'password' => 'not-the-password',
        ])->assertUnauthorized();
        $this->postJson(route('api.v1.auth.login'), [
            'login' => 'mobile_tester',
        ])->assertUnprocessable();
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_blocked_user_cannot_login_or_keep_access(): void
    {
        $user = $this->account();
        $token = $this->login()['access_token'];
        $user->forceFill(['status' => UserStatusEnum::BLOCKED])->save();

        $this->postJson(route('api.v1.auth.login'), [
            'login' => 'mobile_tester', 'password' => 'Secret#pass123',
        ])->assertForbidden();

        $this->withToken($token)->getJson(route('api.v1.me'))->assertForbidden();
        $this->assertDatabaseCount('personal_access_tokens', 1);
    }

    public function test_logout_revokes_only_the_current_device(): void
    {
        $this->account();
        $a = $this->login()['access_token'];
        $b = $this->login()['access_token'];
        $this->assertDatabaseCount('personal_access_tokens', 2);

        $this->withToken($a)->postJson(route('api.v1.auth.logout'))
            ->assertOk();
        $this->assertDatabaseCount('personal_access_tokens', 1);
        $this->assertNull(\Laravel\Sanctum\PersonalAccessToken::findToken($a));
        $this->assertNotNull(\Laravel\Sanctum\PersonalAccessToken::findToken($b));

        // Within one PHPUnit app instance, auth guards may cache the last
        // authenticated user. Each real HTTP request gets a fresh guard.
        $this->app['auth']->forgetGuards();
        $this->withToken($a)->getJson(route('api.v1.me'))->assertUnauthorized();

        $this->app['auth']->forgetGuards();
        $this->withToken($b)->getJson(route('api.v1.me'))->assertOk();
    }

    public function test_expired_token_is_rejected(): void
    {
        $user = $this->account();
        $token = $this->login()['access_token'];
        $user->tokens()->update(['expires_at' => now()->subSecond()]);

        $this->withToken($token)->getJson(route('api.v1.me'))->assertUnauthorized();
    }

    public function test_web_login_still_uses_a_session_not_api_token(): void
    {
        $this->account();

        $this->post(route('auth.login'), [
            'login' => 'mobile_tester', 'password' => 'Secret#pass123',
        ])->assertRedirect();

        $this->assertAuthenticated();
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_alias_login_issues_token_for_canonical_account(): void
    {
        $canonical = $this->account('primary_member');
        $alias = User::factory()->create([
            'username' => 'secondary_member',
            'password' => 'Different#pass123',
            'canonical_user_id' => $canonical->id,
        ]);

        $response = $this->login('secondary_member', 'Different#pass123');

        $this->assertSame($canonical->id, $response['user']['id']);
        $this->assertSame($canonical->id, $canonical->tokens()->sole()->tokenable_id);
        $this->assertDatabaseCount('personal_access_tokens', 1);
        $this->assertTrue(Hash::check('Different#pass123', $alias->password));
    }

    public function test_a_blocked_alias_restricts_existing_canonical_tokens(): void
    {
        $canonical = $this->account();
        $token = $this->login()['access_token'];

        User::factory()->create([
            'username' => 'blocked_alias',
            'canonical_user_id' => $canonical->id,
            'status' => UserStatusEnum::BLOCKED->value,
        ]);

        $this->withToken($token)->getJson(route('api.v1.me'))->assertForbidden();
    }

    public function test_token_with_insufficient_ability_cannot_read_profile(): void
    {
        $user = $this->account();
        $token = $user->createToken('restricted', ['auth:logout'])->plainTextToken;
        $this->withToken($token)->getJson(route('api.v1.me'))->assertForbidden();
        $this->withToken($token)->postJson(route('api.v1.auth.logout'))->assertOk();
    }
    public function test_delete_my_account_revokes_all_devices_and_login(): void
    {
        $user = $this->account();
        $one = $this->login()['access_token'];
        $two = $this->login()['access_token'];

        $this->withToken($one)->deleteJson(route('api.v1.me.destroy'))
            ->assertOk()->assertJsonPath('deleted', true);
        $this->assertSoftDeleted('users', ['id' => $user->id]);
        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->assertNull(\Laravel\Sanctum\PersonalAccessToken::findToken($one));
        $this->assertNull(\Laravel\Sanctum\PersonalAccessToken::findToken($two));

        $this->app['auth']->forgetGuards();
        $this->withToken($two)->getJson(route('api.v1.me'))->assertUnauthorized();
        $this->postJson(route('api.v1.auth.login'), [
            'login' => 'mobile_tester', 'password' => 'Secret#pass123',
        ])->assertUnauthorized();
    }

    public function test_delete_my_account_requires_bearer_and_permission(): void
    {
        $user = $this->account();
        $this->deleteJson(route('api.v1.me.destroy'))->assertUnauthorized();
        $restricted = $user->createToken('read-only', ['profile:read'])->plainTextToken;
        $this->withToken($restricted)->deleteJson(route('api.v1.me.destroy'))->assertForbidden();
        $this->assertNotSoftDeleted('users', ['id' => $user->id]);
        $this->assertDatabaseCount('personal_access_tokens', 1);
    }

    public function test_delete_my_account_conflict_preserves_contact_and_bearer_tokens(): void
    {
        $user = $this->account();
        $contact = $user->contacts()->create([
            'type' => ContactTypeEnum::EMAIL,
            'value' => 'mobile-deletion-conflict@example.org',
            'verified_at' => now(),
        ]);
        DB::table('wallets')->insert([
            'owner_type' => 'user', 'owner_id' => $user->id,
            'type' => 'main', 'currency' => 'RUB', 'real_balance_minor' => 100,
            'bonus_balance_minor' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $one = $this->login()['access_token'];
        $two = $this->login()['access_token'];

        $this->withToken($one)->deleteJson(route('api.v1.me.destroy'))
            ->assertStatus(409)
            ->assertJsonPath('code', 'account_deletion_blocked')
            ->assertJsonPath('reason', 'wallet_balance')
            ->assertJsonPath('message', 'Удаление недоступно. На кошельке остались средства. Обратитесь в поддержку.')
            ->assertJsonMissingPath('deleted');

        $this->assertNotSoftDeleted('users', ['id' => $user->id]);
        $this->assertNotNull($contact->fresh()->verified_at);
        $this->assertTrue($contact->fresh()->ownership_reserved);
        $this->assertDatabaseCount('personal_access_tokens', 2);
        $this->app['auth']->forgetGuards();
        $this->withToken($two)->getJson(route('api.v1.me'))->assertOk()
            ->assertJsonPath('data.id', $user->id);
    }
}
