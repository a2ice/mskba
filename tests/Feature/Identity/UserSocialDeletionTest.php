<?php

namespace Tests\Feature\Identity;

use App\Modules\Identity\Application\Services\RecordedTrustDirectory;
use App\Modules\Identity\Application\Services\UserConnectionAccessService;
use App\Modules\Identity\Application\UseCases\AdminBulkChangeUserDeletionStateHandler;
use App\Modules\Identity\Application\UseCases\AdminForceDeleteUserHandler;
use App\Modules\Identity\Application\UseCases\DeleteOwnAccountHandler;
use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Enums\UserSystemRoleEnum;
use App\Modules\Identity\Domain\Exceptions\UserCannotBeChangedException;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Identity\Domain\Models\UserTrustConnection;
use App\Modules\Invitation\Application\Services\PersonalFriendInvitationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class UserSocialDeletionTest extends TestCase
{
    use RefreshDatabase;

    private function user(array $attributes = []): User
    {
        return User::factory()->create(['status' => UserStatusEnum::CONFIRMED, ...$attributes]);
    }

    private function admin(): User
    {
        return $this->user(['system_role' => UserSystemRoleEnum::SUPERADMIN, 'password' => 'Secret#pass123']);
    }

    private function fixture(): array
    {
        config()->set('features.invitations.personal_friends', true);
        config()->set('features.invitations.directed_trust_privacy', true);
        $target = $this->user();
        $friend = $this->user();
        $sender = $this->user();
        $recipient = $this->user();
        $service = app(PersonalFriendInvitationService::class);
        $completed = $service->issue($target, $friend);
        $service->respond($completed, $friend, 'accept');
        $incoming = $service->issue($sender, $target);
        $outgoing = $service->issue($target, $recipient);
        $unrelated = $service->issue($sender, $recipient);

        return [$target, $friend, $completed, $incoming, $outgoing, $unrelated];
    }

    public function test_admin_delete_restore_and_reconfirmation_do_not_restore_trust_or_invites(): void
    {
        [$target, $friend, $completed, $incoming, $outgoing, $unrelated] = $this->fixture();
        $admin = $this->admin();
        $access = app(UserConnectionAccessService::class);
        $this->assertTrue($access->allows($target, $friend));
        $this->assertTrue($access->allows($friend, $target));
        $handler = app(AdminBulkChangeUserDeletionStateHandler::class);
        $handler->delete($admin, [$target->id]);

        $this->assertSoftDeleted('users', ['id' => $target->id]);
        $this->assertDatabaseCount('user_trust_connections', 2);
        $this->assertSame(0, UserTrustConnection::query()->whereNull('removed_at')->count());
        $this->assertSame(2, DB::table('user_trust_connection_events')->where('action', 'removed')
            ->where('actor_user_id', $admin->id)->count());
        $this->assertSame('completed', $completed->fresh()->status);
        $this->assertSame('revoked', $incoming->fresh()->status);
        $this->assertSame('revoked', $outgoing->fresh()->status);
        $this->assertSame('pending', $unrelated->fresh()->status);

        $handler->restore($admin, [$target->id]);
        $restored = $target->fresh();
        $this->assertSame(UserStatusEnum::UNCONFIRMED, $restored->status);
        $restored->forceFill(['status' => UserStatusEnum::CONFIRMED])->save();
        $this->assertFalse($access->allows($restored, $friend));
        $this->assertFalse($access->allows($friend, $restored));
        $this->assertSame([], app(RecordedTrustDirectory::class)->peers($restored)->pluck('id')->all());
        $this->assertSame(2, DB::table('user_trust_connection_events')->where('action', 'removed')->count());
        $this->assertSame('revoked', $incoming->fresh()->status);
        $this->assertSame('revoked', $outgoing->fresh()->status);
        app(PersonalFriendInvitationService::class)->respond($completed->fresh(), $friend, 'accept');
        $this->assertSame(0, UserTrustConnection::query()->whereNull('removed_at')->count());
    }

    public function test_self_delete_includes_historical_aliases_and_preserves_receipts(): void
    {
        [$target, $friend, $completed, $incoming, $outgoing, $unrelated] = $this->fixture();
        $alias = $this->user(['canonical_user_id' => $target->id]);
        $alias->delete();
        $historical = UserTrustConnection::query()->create([
            'owner_user_id' => $alias->id, 'trusted_user_id' => $friend->id,
        ]);

        app(DeleteOwnAccountHandler::class)->handle($target);
        $this->assertSoftDeleted('users', ['id' => $target->id]);
        $this->assertNotNull($historical->fresh()->removed_at);
        $this->assertSame(0, UserTrustConnection::query()->whereNull('removed_at')->count());
        $this->assertSame('completed', $completed->fresh()->status);
        $this->assertSame('revoked', $incoming->fresh()->status);
        $this->assertSame('revoked', $outgoing->fresh()->status);
        $this->assertSame('pending', $unrelated->fresh()->status);
    }

    public function test_legacy_deleted_account_is_suppressed_at_restore_and_anonymization(): void
    {
        [$target, $friend, $completed, $incoming] = $this->fixture();
        $admin = $this->admin();
        $target->delete();
        app(AdminBulkChangeUserDeletionStateHandler::class)->restore($admin, [$target->id]);
        $this->assertSame(0, UserTrustConnection::query()->whereNull('removed_at')->count());
        $this->assertSame('revoked', $incoming->fresh()->status);
        $this->assertSame('completed', $completed->fresh()->status);
        $target = $target->fresh();
        $target->delete();
        app(AdminForceDeleteUserHandler::class)->handle(
            $admin, $target->id, $target->username ?: 'ID '.$target->id, 'Secret#pass123', 'Проверка обезличивания.',
        );
        $this->assertTrue(User::withTrashed()->findOrFail($target->id)->isAnonymized());
        $this->assertDatabaseCount('user_trust_connections', 2);
        $this->assertSame(4, DB::table('user_trust_connection_events')->count());
        $this->assertSame('completed', $completed->fresh()->status);
    }

    public function test_financial_deletion_guard_does_not_change_trust_or_pending_invitations(): void
    {
        [$target, $friend, $completed, $incoming, $outgoing] = $this->fixture();
        DB::table('wallets')->insert([
            'owner_type' => 'user', 'owner_id' => $target->id,
            'type' => 'main', 'currency' => 'RUB', 'real_balance_minor' => 100,
            'bonus_balance_minor' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        try {
            app(DeleteOwnAccountHandler::class)->handle($target);
            $this->fail('Deletion with protected funds must fail.');
        } catch (UserCannotBeChangedException $exception) {
            $this->assertNotSoftDeleted('users', ['id' => $target->id]);
            $this->assertSame(2, UserTrustConnection::query()->whereNull('removed_at')->count());
            $this->assertSame('pending', $incoming->fresh()->status);
            $this->assertSame('pending', $outgoing->fresh()->status);
            $this->assertSame('completed', $completed->fresh()->status);
        }
    }
}
