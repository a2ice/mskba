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
use App\Modules\Identity\Domain\Events\UserFirstLogin;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Identity\Presentation\Mail\TemporaryPasswordMail;
use App\Modules\Notification\Domain\Models\UserNotification;
use App\Modules\Notification\Infrastructure\Listeners\CreateWelcomeNotification;
use App\Modules\Telegram\Application\DTO\TelegramUserIdentityDTO;
use App\Modules\Telegram\Application\Services\TelegramPollVoterIdentity;
use App\Modules\Telegram\Application\UseCases\ResolveTelegramUserHandler;
use App\Modules\Telegram\Domain\Models\TelegramAccount;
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
        $this->assertSame($primary->id, $credentials->verify('merge-fixture@example.test', 'Primary#Pass123')->user?->id);
        $this->assertTrue($credentials->verify('primary_fixture', 'Primary#Pass123')->successful());
        $this->assertSame($primary->id, Auth::createUserProvider('users')->retrieveById($primary->id)->id);

        $this->expectException(\InvalidArgumentException::class);
        app(CanonicalUserResolver::class)->resolve($source);
    }

    public function test_inherited_contact_can_recover_primary_but_stale_session_is_rejected(): void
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
        Mail::assertSent(TemporaryPasswordMail::class, 1);
        $this->assertNotSame($passwordHash, $primary->fresh()->password);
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

    public function test_vk_binding_is_retained_without_reactivating_source_account(): void
    {
        $primary = User::factory()->create(['username' => 'primary_fixture', 'password' => 'Fixture#Pass123']);
        $source = User::factory()->create(['username' => 'source_fixture', 'password' => 'Source#Pass123']);
        $staff = User::factory()->create(['system_role' => Role::SUPERADMIN, 'status' => UserStatusEnum::CONFIRMED]);
        $primary->createProfile([]);
        $binding = VkAccount::query()->create(['user_id' => $source->id, 'vk_user_id' => '999']);
        $candidate = app(UserDuplicateDetector::class)->observeEvidence($primary, $source, UserDuplicateEvidenceTypeEnum::MANUAL, 'fixture');
        app(ResolveUserDuplicateHandler::class)->merge($candidate, $primary->id, $staff);
        $this->assertSame($primary->id, $binding->fresh()->user_id);
        $this->assertTrue($source->fresh()->isIdentityAuthenticationRevoked());
        $this->assertNull($source->fresh()->password);
    }

    public function test_inherited_telegram_binding_resolves_to_primary(): void
    {
        $primary = User::factory()->create(['username' => 'primary_fixture', 'password' => 'Fixture#Pass123']);
        $source = User::factory()->create();
        $staff = User::factory()->create(['system_role' => Role::SUPERADMIN, 'status' => UserStatusEnum::CONFIRMED]);
        $binding = TelegramAccount::query()->create(['user_id' => $source->id, 'telegram_user_id' => 999]);
        $candidate = app(UserDuplicateDetector::class)->observeEvidence($primary, $source, UserDuplicateEvidenceTypeEnum::MANUAL, 'fixture');
        app(ResolveUserDuplicateHandler::class)->merge($candidate, $primary->id, $staff);
        $this->assertSame('linked', app(TelegramPollVoterIdentity::class)->resolve($binding->fresh())['state']);
        $result = app(ResolveTelegramUserHandler::class)->handle(
            new TelegramUserIdentityDTO(
                999, null, null, null, null, null, [], 'telegram_chat_callback',
                UserRegistrationChannelEnum::TELEGRAM_CHAT,
            ),
        );
        $this->assertSame($primary->id, $result['user']->id);
        $this->assertTrue($source->fresh()->isIdentityAuthenticationRevoked());
    }

    public function test_merge_archives_source_welcome_and_creates_relevant_notification(): void
    {
        $primary = User::factory()->create(['username' => 'primary_fixture', 'password' => 'Fixture#Pass123']);
        $source = User::factory()->create(['username' => 'source_fixture']);
        $staff = User::factory()->create(['system_role' => Role::SUPERADMIN, 'status' => UserStatusEnum::CONFIRMED]);
        $welcome = UserNotification::query()->create([
            'user_id' => $source->id, 'type' => 'system', 'status' => 'new',
            'title' => 'Welcome', 'body' => 'Registration', 'payload' => ['source' => 'identity.registration'],
        ]);
        $other = UserNotification::query()->create([
            'user_id' => $source->id, 'type' => 'system', 'status' => 'new',
            'title' => 'Other notice', 'body' => 'Keep unread',
        ]);
        $candidate = app(UserDuplicateDetector::class)->observeEvidence($primary, $source, UserDuplicateEvidenceTypeEnum::MANUAL, 'fixture');
        app(ResolveUserDuplicateHandler::class)->merge($candidate, $primary->id, $staff);

        $this->assertSame('read', $welcome->fresh()->status->value);
        $this->assertNotNull($welcome->fresh()->read_at);
        $this->assertSame('new', $other->fresh()->status->value);
        $notice = UserNotification::query()->where('user_id', $primary->id)
            ->where('payload->source', 'identity.merged')->sole();
        $this->assertSame('new', $notice->status->value);
        $this->assertSame($source->id, $notice->payload['source_user_id']);
        $this->assertSame($candidate->id, $notice->payload['candidate_id']);

        app(CreateWelcomeNotification::class)
            ->handle(new UserFirstLogin($source->id));
        $this->assertSame(1, UserNotification::query()
            ->whereIn('user_id', [$primary->id, $source->id])->where('payload->source', 'identity.registration')->count());
    }
}
