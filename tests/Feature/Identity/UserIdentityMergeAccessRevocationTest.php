<?php

namespace Tests\Feature\Identity;

use App\Modules\Identity\Application\Services\CanonicalUserResolver;
use App\Modules\Identity\Application\Services\CredentialAuthenticationService;
use App\Modules\Identity\Application\Services\UserDuplicateDetector;
use App\Modules\Identity\Application\UseCases\ResolveUserDuplicateHandler;
use App\Modules\Identity\Domain\Enums\UserDuplicateEvidenceTypeEnum;
use App\Modules\Identity\Domain\Enums\UserRegistrationChannelEnum;
use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Enums\UserSystemRoleEnum as Role;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Telegram\Application\DTO\TelegramUserIdentityDTO;
use App\Modules\Telegram\Application\Services\TelegramPollVoterIdentity;
use App\Modules\Telegram\Application\UseCases\ResolveTelegramUserHandler;
use App\Modules\Telegram\Domain\Models\TelegramAccount;
use App\Modules\Vk\Application\DTO\VkUserIdentityDTO;
use App\Modules\Vk\Application\UseCases\LinkVkIdentityHandler;
use App\Modules\Vk\Domain\Models\VkAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

final class UserIdentityMergeAccessRevocationTest extends TestCase
{
    use RefreshDatabase;

    public function test_merge_revokes_source_family_and_preserves_primary_sessions_and_history(): void
    {
        $primary = User::factory()->create(['username' => 'primary_fixture', 'password' => 'Primary#Pass123', 'remember_token' => 'primary-cookie']);
        $source = User::factory()->create(['username' => 'source_fixture', 'password' => 'Source#Pass123', 'remember_token' => 'source-cookie']);
        $alias = User::factory()->create(['username' => 'source_alias_fixture', 'password' => 'Alias#Pass123', 'remember_token' => 'alias-cookie']);
        $alias->forceFill(['canonical_user_id' => $source->id])->save();
        $staff = User::factory()->create(['system_role' => Role::SUPERADMIN, 'status' => UserStatusEnum::CONFIRMED]);
        $contact = $source->contacts()->create(['type' => 'email', 'value' => 'merge-fixture@example.test', 'verified_at' => now()]);
        foreach ([$primary, $source, $alias] as $user) {
            $user->createToken('fixture');
            DB::table('sessions')->insert(['id' => 'fixture-'.$user->id, 'user_id' => $user->id, 'payload' => '', 'last_activity' => now()->timestamp]);
        }

        config(['session.driver' => 'database']);
        $candidate = app(UserDuplicateDetector::class)->observeEvidence($primary, $source, UserDuplicateEvidenceTypeEnum::MANUAL, 'fixture');
        app(ResolveUserDuplicateHandler::class)->merge($candidate, $primary->id, $staff);

        foreach ([$source, $alias] as $user) {
            $user->refresh();
            $this->assertSame($primary->id, $user->canonical_user_id);
            $this->assertTrue($user->isIdentityAuthenticationRevoked());
            $this->assertNull($user->password);
            $this->assertNull($user->remember_token);
            $this->assertSame(0, $user->tokens()->count());
            $this->assertDatabaseMissing('sessions', ['id' => 'fixture-'.$user->id]);
            $this->assertNull(Auth::createUserProvider('users')->retrieveById($user->id));
            $this->assertNull(Auth::createUserProvider('users')->retrieveByToken($user->id, $user->id === $source->id ? 'source-cookie' : 'alias-cookie'));
        }

        $this->assertFalse($primary->fresh()->isIdentityAuthenticationRevoked());
        $this->assertSame('primary-cookie', $primary->fresh()->remember_token);
        $this->assertSame(1, $primary->tokens()->count());
        $this->assertDatabaseHas('sessions', ['id' => 'fixture-'.$primary->id]);
        $this->assertSame($source->id, $contact->fresh()->contactable_id);

        $credentials = app(CredentialAuthenticationService::class);
        $this->assertFalse($credentials->verify('source_fixture', 'Source#Pass123')->successful());
        $this->assertFalse($credentials->verify('source_fixture', 'Primary#Pass123')->successful());
        $this->assertFalse($credentials->verify('source_alias_fixture', 'Alias#Pass123')->successful());
        $this->assertFalse($credentials->verify('merge-fixture@example.test', 'Primary#Pass123')->successful());
        $this->assertTrue($credentials->verify('primary_fixture', 'Primary#Pass123')->successful());
        $this->assertSame($primary->id, Auth::createUserProvider('users')->retrieveById($primary->id)->id);

        $this->expectException(\InvalidArgumentException::class);
        app(CanonicalUserResolver::class)->resolve($source);
    }

    public function test_revoked_contact_cannot_reset_primary_password_and_stale_session_is_rejected(): void
    {
        $primary = User::factory()->create(['username' => 'primary_fixture', 'password' => 'Primary#Pass123', 'status' => UserStatusEnum::CONFIRMED]);
        $source = User::factory()->create(['username' => 'source_fixture', 'password' => 'Source#Pass123', 'status' => UserStatusEnum::CONFIRMED]);
        $staff = User::factory()->create(['system_role' => Role::SUPERADMIN, 'status' => UserStatusEnum::CONFIRMED]);
        $source->contacts()->create(['type' => 'email', 'value' => 'revoked-fixture@example.test', 'verified_at' => now()]);
        $candidate = app(UserDuplicateDetector::class)->observeEvidence($primary, $source, UserDuplicateEvidenceTypeEnum::MANUAL, 'fixture');
        $staleSource = $source->fresh();
        $passwordHash = $primary->password;
        app(ResolveUserDuplicateHandler::class)->merge($candidate, $primary->id, $staff);

        config(['mail.default' => 'smtp']);
        Mail::fake();
        $this->postJson(route('auth.restore'), ['contact' => 'revoked-fixture@example.test'])->assertOk();
        Mail::assertNothingSent();
        $this->assertSame($passwordHash, $primary->fresh()->password);
        $this->actingAs($staleSource)->getJson(route('account'))->assertUnauthorized();
        $this->assertGuest();
    }

    public function test_merge_cannot_remove_the_only_login_route(): void
    {
        $primary = User::factory()->create(['username' => 'primary_fixture', 'password' => null]);
        $source = User::factory()->create(['username' => 'source_fixture', 'password' => 'Fixture#Pass123']);
        $staff = User::factory()->create(['system_role' => Role::SUPERADMIN, 'status' => UserStatusEnum::CONFIRMED]);
        $candidate = app(UserDuplicateDetector::class)->observeEvidence($primary, $source, UserDuplicateEvidenceTypeEnum::MANUAL, 'fixture');
        try {
            app(ResolveUserDuplicateHandler::class)->merge($candidate, $primary->id, $staff);
            $this->fail('Merge removed the last login route.');
        } catch (\InvalidArgumentException $exception) {
            $this->assertStringContainsString('способа входа', $exception->getMessage());
        }
        $this->assertNull($source->fresh()->canonical_user_id);
        $this->assertFalse($source->fresh()->isIdentityAuthenticationRevoked());
        $this->assertNotNull($source->fresh()->password);
        $primary->forceFill(['password' => 'NewPrimary#Pass123'])->save();
        app(ResolveUserDuplicateHandler::class)->merge($candidate, $primary->id, $staff);
        $this->assertTrue($source->fresh()->isIdentityAuthenticationRevoked());
    }

    public function test_vk_binding_requires_new_link_flow_and_cannot_reactivate_source_account(): void
    {
        $primary = User::factory()->create(['username' => 'primary_fixture', 'password' => 'Fixture#Pass123']);
        $source = User::factory()->create(['username' => 'source_fixture', 'password' => 'Source#Pass123']);
        $staff = User::factory()->create(['system_role' => Role::SUPERADMIN, 'status' => UserStatusEnum::CONFIRMED]);
        $primary->createProfile([]);
        $binding = VkAccount::query()->create(['user_id' => $source->id, 'vk_user_id' => '999']);
        $candidate = app(UserDuplicateDetector::class)->observeEvidence($primary, $source, UserDuplicateEvidenceTypeEnum::MANUAL, 'fixture');
        $old = now()->timestamp;
        app(ResolveUserDuplicateHandler::class)->merge($candidate, $primary->id, $staff);
        $identity = new VkUserIdentityDTO('999', 'Fixture', null, null, []);
        $link = app(LinkVkIdentityHandler::class);

        foreach ([null, $old] as $issuedAt) {
            try {
                $link->handle($primary, $identity, $issuedAt);
                $this->fail('Old link flow restored revoked binding.');
            } catch (\InvalidArgumentException) {
                $this->assertSame($source->id, $binding->fresh()->user_id);
            }
        }
        $this->travel(2)->seconds();
        $this->assertSame('linked', $link->handle($primary, $identity, now()->timestamp)['status']);
        $this->assertSame($primary->id, $binding->fresh()->user_id);
        $this->assertTrue($source->fresh()->isIdentityAuthenticationRevoked());
        $this->assertNull($source->fresh()->password);
    }

    public function test_revoked_telegram_binding_cannot_vote_or_authenticate(): void
    {
        $primary = User::factory()->create(['username' => 'primary_fixture', 'password' => 'Fixture#Pass123']);
        $source = User::factory()->create();
        $staff = User::factory()->create(['system_role' => Role::SUPERADMIN, 'status' => UserStatusEnum::CONFIRMED]);
        $binding = TelegramAccount::query()->create(['user_id' => $source->id, 'telegram_user_id' => 999]);
        $candidate = app(UserDuplicateDetector::class)->observeEvidence($primary, $source, UserDuplicateEvidenceTypeEnum::MANUAL, 'fixture');
        app(ResolveUserDuplicateHandler::class)->merge($candidate, $primary->id, $staff);
        $this->assertSame('excluded', app(TelegramPollVoterIdentity::class)->resolve($binding->fresh())['state']);
        $this->expectException(\InvalidArgumentException::class);
        app(ResolveTelegramUserHandler::class)->handle(
            new TelegramUserIdentityDTO(
                999, null, null, null, null, null, [], 'telegram_chat_callback',
                UserRegistrationChannelEnum::TELEGRAM_CHAT,
            ),
        );
    }
}
