<?php

namespace Tests\Feature\Identity;

use App\Modules\Identity\Application\UseCases\CreateUserAccountHandler;
use App\Modules\Identity\Domain\Enums\UserRegistrationChannelEnum;
use App\Modules\Identity\Domain\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

final class UserIdentifierNamespaceTest extends TestCase
{
    use RefreshDatabase;

    public function test_database_rejects_case_insensitive_cross_column_claims_in_both_directions(): void
    {
        $owner = User::factory()->create(['username' => 'owner_login']);
        $owner->forceFill(['nickname' => 'owner_nick'])->save();
        $other = User::factory()->create(['username' => 'other_login']);

        foreach ([
            fn () => User::factory()->create(['username' => 'OWNER_NICK']),
            fn () => DB::table('users')->where('id', $other->id)->update(['nickname' => 'OWNER_LOGIN']),
            fn () => DB::table('users')->where('id', $other->id)->update(['username' => 'OWNER_LOGIN']),
            fn () => DB::table('users')->where('id', $other->id)->update(['nickname' => 'OWNER_NICK']),
        ] as $attempt) {
            try {
                DB::transaction($attempt);
                $this->fail('A conflicting identifier was accepted.');
            } catch (UniqueConstraintViolationException) {
                $this->assertSame('other_login', $other->fresh()->username);
                $this->assertNull($other->fresh()->nickname);
            }
        }

        $owner->delete();
        $this->expectException(UniqueConstraintViolationException::class);
        DB::transaction(fn () => DB::table('users')->where('id', $other->id)->update(['nickname' => 'owner_login']));
    }

    public function test_same_canonical_identity_can_reuse_own_login_as_nickname(): void
    {
        $owner = User::factory()->create(['username' => 'owner_login']);
        $alias = User::factory()->create(['username' => 'alias_login']);
        $alias->forceFill(['canonical_user_id' => $owner->id])->save();

        $owner->forceFill(['nickname' => 'owner_login'])->save();
        $this->assertSame('owner_login', $owner->fresh()->nickname);
        $owner->forceFill(['nickname' => 'alias_login'])->save();
        $this->assertSame('alias_login', $owner->fresh()->nickname);
    }

    public function test_account_creation_use_case_returns_validation_for_occupied_nickname(): void
    {
        $owner = User::factory()->create(['username' => 'owner_login']);
        $owner->forceFill(['nickname' => 'owner_nick'])->save();

        try {
            app(CreateUserAccountHandler::class)->handle(
                'OWNER_NICK',
                'StrongPass1!',
                UserRegistrationChannelEnum::SITE_FULL_REGISTRATION,
            );
            $this->fail('Account creation bypassed identifier availability.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('username', $exception->errors());
        }

        $this->assertDatabaseCount('users', 1);
    }
}
