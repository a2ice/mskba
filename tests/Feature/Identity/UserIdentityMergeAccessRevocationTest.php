<?php

namespace Tests\Feature\Identity;

use App\Modules\Identity\Application\Services\CanonicalUserResolver;
use App\Modules\Identity\Application\Services\CredentialAuthenticationService;
use App\Modules\Identity\Application\Services\UserDuplicateDetector;
use App\Modules\Identity\Application\UseCases\ResolveUserDuplicateHandler;
use App\Modules\Identity\Domain\Enums\UserDuplicateEvidenceTypeEnum;
use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Enums\UserSystemRoleEnum as Role;
use App\Modules\Identity\Domain\Models\User;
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
}
