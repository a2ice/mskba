<?php

namespace Tests\Feature\Identity;

use App\Modules\Contact\Domain\Enums\ContactTypeEnum;
use App\Modules\Contact\Domain\Models\Contact;
use App\Modules\Identity\Application\UseCases\AdminBulkChangeUserDeletionStateHandler;
use App\Modules\Identity\Application\UseCases\AdminForceDeleteUserHandler;
use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Enums\UserSystemRoleEnum;
use App\Modules\Identity\Domain\Exceptions\UserCannotBeChangedException;
use App\Modules\Identity\Domain\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class AdminUserDeletionLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create([
            'system_role' => UserSystemRoleEnum::SUPERADMIN,
            'status' => UserStatusEnum::CONFIRMED,
            'password' => 'Secret#pass123',
        ]);
    }

    public function test_admin_soft_delete_releases_contacts_and_restore_does_not_reconfirm(): void
    {
        $actor = $this->admin();
        $target = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
        $target->createToken('test');
        $email = $target->contacts()->create([
            'type' => ContactTypeEnum::EMAIL,
            'value' => 'restore-admin@example.org',
            'verified_at' => now(),
            'is_primary' => true,
        ]);
        $handler = app(AdminBulkChangeUserDeletionStateHandler::class);
        $handler->delete($actor, [$target->id], 'Проверка удаления аккаунта.');
        $this->assertSoftDeleted('users', ['id' => $target->id]);
        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->assertNull(Contact::withTrashed()->findOrFail($email->id)->verified_at);
        $this->assertFalse(Contact::withTrashed()->findOrFail($email->id)->ownership_reserved);

        $replacement = User::factory()->create();
        $replacement->contacts()->create([
            'type' => ContactTypeEnum::EMAIL,
            'value' => $email->value,
            'verified_at' => now(),
        ]);
        $handler->restore($actor, [$target->id], 'Проверка восстановления аккаунта.');

        $this->assertSame(UserStatusEnum::UNCONFIRMED, $target->fresh()->status);
        $this->assertSame($target->username, $target->fresh()->username);
        $this->assertNull($email->fresh()->verified_at);
        $this->assertDatabaseHas('audit_logs', [
            'auditable_id' => $target->id, 'event' => 'admin_user_restored',
        ]);
    }

    public function test_permanent_deletion_scrubs_private_fixture_and_preserves_identity(): void
    {
        $actor = $this->admin();
        $target = User::factory()->create(['username' => 'deletion_fixture']);
        $profile = $target->createProfile(['first_name' => 'Personal', 'last_name' => 'Name', 'birth_date' => '1990-01-01']);
        $target->forceFill(['nickname' => 'fixture_guard', 'password' => 'Old#pass123'])->save();
        $target->createToken('fixture');
        $contact = $target->contacts()->create([
            'type' => ContactTypeEnum::EMAIL,
            'value' => 'force-fixture@example.org',
            'verified_at' => now(),
        ]);
        app(AdminBulkChangeUserDeletionStateHandler::class)->delete($actor, [$target->id]);
        app(AdminForceDeleteUserHandler::class)->handle(
            $actor, $target->id, $target->username, 'Secret#pass123', 'Удаление тестового аккаунта.',
        );

        $deleted = User::withTrashed()->findOrFail($target->id);
        $this->assertTrue($deleted->trashed());
        $this->assertTrue($deleted->isAnonymized());
        $this->assertSame('deleted_'.$target->id, $deleted->username);
        $this->assertSame($deleted->username, $deleted->nickname);
        $this->assertNull($deleted->password);
        $this->assertDatabaseHas('profiles', ['id' => $profile->id, 'user_id' => $target->id,
            'first_name' => 'deleted', 'last_name' => 'deleted', 'birth_date' => null]);
        $this->assertDatabaseHas('contacts', ['id' => $contact->id, 'value' => 'deleted_'.$contact->id,
            'verified_at' => null, 'ownership_reserved' => false]);
        $this->assertDatabaseMissing('contacts', ['value' => 'force-fixture@example.org']);
        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->assertDatabaseHas('reserved_usernames', ['identifier' => 'deletion_fixture']);
        $this->assertDatabaseHas('reserved_usernames', ['identifier' => 'fixture_guard']);
        $this->assertDatabaseHas('audit_logs', [
            'auditable_id' => $target->id, 'event' => 'admin_user_anonymized',
        ]);
    }

    public function test_model_does_not_allow_physical_deletion(): void
    {
        $target = User::factory()->create(['username' => 'no_hard_delete']);
        $target->delete();
        foreach ([fn () => $target->forceDelete(), fn () => $target->forceDeleteQuietly()] as $attempt) {
            try {
                $attempt();
                $this->fail('A user model allowed physical deletion.');
            } catch (UserCannotBeChangedException) {
                $this->assertSoftDeleted('users', ['id' => $target->id]);
            }
        }
    }

    public function test_anonymized_identity_cannot_be_restored_or_physically_removed(): void
    {
        $actor = $this->admin();
        $target = User::factory()->create(['username' => 'irreversible_fixture']);
        $target->delete();
        app(AdminForceDeleteUserHandler::class)->handle(
            $actor, $target->id, $target->username, 'Secret#pass123', 'Проверка необратимости.',
        );

        try {
            app(AdminBulkChangeUserDeletionStateHandler::class)->restore($actor, [$target->id]);
            $this->fail('Anonymized account was restored.');
        } catch (UserCannotBeChangedException) {
            $this->assertTrue(User::withTrashed()->findOrFail($target->id)->isAnonymized());
        }
        foreach ([
            fn () => DB::table('users')->where('id', $target->id)->update(['deleted_at' => null]),
            fn () => DB::table('users')->where('id', $target->id)->update(['anonymized_at' => null]),
            fn () => DB::table('users')->where('id', $target->id)->delete(),
            fn () => User::factory()->create(['username' => 'DELETED_999999']),
        ] as $attempt) {
            try {
                DB::transaction($attempt);
                $this->fail('Storage allowed reversal or reuse of the technical namespace.');
            } catch (QueryException) {
                $this->assertTrue(User::withTrashed()->findOrFail($target->id)->isAnonymized());
            }
        }
        $this->assertSoftDeleted('users', ['id' => $target->id]);
    }

    public function test_permanent_deletion_refuses_nonempty_wallet_and_leaves_everything_intact(): void
    {
        $actor = $this->admin();
        $target = User::factory()->create(['username' => 'wallet_fixture']);
        DB::table('wallets')->insert([
            'owner_type' => 'user', 'owner_id' => $target->id,
            'type' => 'main', 'currency' => 'RUB', 'real_balance_minor' => 100,
            'bonus_balance_minor' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $target->delete();

        try {
            app(AdminForceDeleteUserHandler::class)->handle(
                $actor, $target->id, $target->username, 'Secret#pass123', 'Проверка защиты средств.',
            );
            $this->fail('A user with protected funds must not be deleted.');
        } catch (UserCannotBeChangedException $exception) {
            $this->assertStringContainsString('кошельке', $exception->getMessage());
        }

        $this->assertSoftDeleted('users', ['id' => $target->id]);
        $this->assertDatabaseHas('wallets', ['owner_id' => $target->id, 'real_balance_minor' => 100]);
        $this->assertDatabaseMissing('reserved_usernames', ['identifier' => 'wallet_fixture']);
    }

    public function test_permanent_deletion_rejects_admin_and_active_target(): void
    {
        $actor = $this->admin();
        $target = User::factory()->create(['username' => 'active_fixture']);
        $handler = app(AdminForceDeleteUserHandler::class);

        try {
            $handler->handle($actor, $target->id, $target->username, 'Secret#pass123', 'Проверка активного аккаунта.');
            $this->fail('An active target must not be permanently deleted.');
        } catch (UserCannotBeChangedException) {
            $this->assertNotSoftDeleted('users', ['id' => $target->id]);
        }

        $ordinaryAdmin = User::factory()->create([
            'system_role' => UserSystemRoleEnum::ADMIN,
            'status' => UserStatusEnum::CONFIRMED,
            'password' => 'Secret#pass123',
        ]);
        $target->delete();
        $this->expectException(UserCannotBeChangedException::class);
        $handler->handle($ordinaryAdmin, $target->id, $target->username, 'Secret#pass123', 'Проверка полномочий аккаунта.');
    }

    public function test_soft_deletion_does_not_release_contact_when_wallet_has_funds(): void
    {
        $actor = $this->admin();
        $target = User::factory()->create(['username' => 'wallet_soft_fixture']);
        $contact = $target->contacts()->create([
            'type' => ContactTypeEnum::EMAIL,
            'value' => 'wallet-soft@example.org',
            'verified_at' => now(),
        ]);
        DB::table('wallets')->insert([
            'owner_type' => 'user', 'owner_id' => $target->id,
            'type' => 'main', 'currency' => 'RUB', 'real_balance_minor' => 100,
            'bonus_balance_minor' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);

        try {
            app(AdminBulkChangeUserDeletionStateHandler::class)->delete($actor, [$target->id]);
            $this->fail('Deletion with unresolved funds must be refused.');
        } catch (UserCannotBeChangedException $exception) {
            $this->assertSame(409, $exception->getCode());
        }
        $this->assertNotSoftDeleted('users', ['id' => $target->id]);
        $this->assertNotNull($contact->fresh()->verified_at);
        $this->assertTrue($contact->fresh()->ownership_reserved);
    }

    public function test_self_deletion_returns_conflict_without_logging_user_out(): void
    {
        $target = User::factory()->create(['username' => 'wallet_self_fixture']);
        DB::table('wallets')->insert([
            'owner_type' => 'user', 'owner_id' => $target->id,
            'type' => 'main', 'currency' => 'RUB', 'real_balance_minor' => 100,
            'bonus_balance_minor' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($target)->delete(route('account.destroy'))
            ->assertRedirect(route('account.settings'))->assertSessionHas('error');
        $this->assertAuthenticatedAs($target);
        $this->assertNotSoftDeleted('users', ['id' => $target->id]);
    }

    public function test_permanent_deletion_retains_profile_with_media_dependency(): void
    {
        $actor = $this->admin();
        $target = User::factory()->create(['username' => 'media_fixture']);
        $target->createProfile([]);
        $profile = $target->profile()->firstOrFail();
        $mediaId = DB::table('media')->insertGetId([
            'mediable_type' => 'profile', 'mediable_id' => $profile->id,
            'path' => 'test/avatar.png', 'collection' => 'avatar',
        ]);
        app(AdminBulkChangeUserDeletionStateHandler::class)->delete($actor, [$target->id]);

        try {
            app(AdminForceDeleteUserHandler::class)->handle(
                $actor, $target->id, $target->username, 'Secret#pass123', 'Проверка сохранности медиа.',
            );
            $this->fail('A profile with an unresolved media dependency must be retained.');
        } catch (UserCannotBeChangedException $exception) {
            $this->assertStringContainsString('медиа', $exception->getMessage());
        }

        $this->assertSoftDeleted('users', ['id' => $target->id]);
        $this->assertDatabaseHas('profiles', ['id' => $profile->id]);
        $this->assertDatabaseHas('media', ['id' => $mediaId, 'mediable_id' => $profile->id]);
        $this->assertDatabaseMissing('reserved_usernames', ['identifier' => 'media_fixture']);
    }
}
