<?php

namespace Tests\Feature\Identity;

use App\Modules\Identity\Application\Services\UserConnectionAccessService;
use App\Modules\Identity\Application\UseCases\AdminForceDeleteUserHandler;
use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Enums\UserSystemRoleEnum;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Identity\Domain\Models\UserTrustConnection;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class UserTrustConnectionStorageTest extends TestCase
{
    use RefreshDatabase;

    private function connection(User $owner, User $trusted): UserTrustConnection
    {
        return UserTrustConnection::query()->create([
            'owner_user_id' => $owner->id,
            'trusted_user_id' => $trusted->id,
        ]);
    }

    private function record(UserTrustConnection $connection, string $key, string $action = 'granted'): void
    {
        $connection->events()->create([
            'actor_user_id' => $connection->owner_user_id,
            'action' => $action,
            'event_key' => $key,
            'source_type' => 'event_invitation',
            'source_id' => 42,
            'reason' => 'Acceptance of an event invitation',
            'occurred_at' => now(),
        ]);
    }

    public function test_directions_are_independent_and_removal_preserves_provenance(): void
    {
        [$a, $b] = User::factory()->count(2)->create()->all();
        $outgoing = $this->connection($a, $b);
        $incoming = $this->connection($b, $a);
        $this->record($outgoing, 'event-invitation:42:accepted');
        $this->record($incoming, 'event-invitation:42:accepted');
        $outgoing->update(['removed_at' => now()]);
        $this->record($outgoing, 'manual-removal:1', 'removed');

        $this->assertNotNull($outgoing->fresh()->removed_at);
        $this->assertNull($incoming->fresh()->removed_at);
        $this->assertSame(2, $outgoing->events()->count());
        $this->assertSame(1, $incoming->events()->count());
        $this->assertSame(42, $incoming->events()->firstOrFail()->source_id);
    }

    public function test_removed_pair_still_prevents_duplicate_connection(): void
    {
        [$a, $b] = User::factory()->count(2)->create()->all();
        $this->connection($a, $b)->update(['removed_at' => now()]);
        $this->expectException(QueryException::class);
        $this->connection($a, $b);
    }

    public function test_self_connection_is_rejected_by_storage(): void
    {
        $user = User::factory()->create();
        $this->expectException(QueryException::class);
        $this->connection($user, $user);
    }

    public function test_self_connection_update_is_rejected_by_storage(): void
    {
        [$a, $b] = User::factory()->count(2)->create()->all();
        $connection = $this->connection($a, $b);
        $this->expectException(QueryException::class);
        $connection->update(['trusted_user_id' => $a->id]);
    }

    public function test_duplicate_source_event_key_is_rejected_for_same_direction(): void
    {
        [$a, $b] = User::factory()->count(2)->create()->all();
        $connection = $this->connection($a, $b);
        $this->record($connection, 'event-invitation:42:accepted');
        $this->expectException(QueryException::class);
        $this->record($connection, 'event-invitation:42:accepted');
    }

    public function test_soft_deletion_keeps_storage_and_hard_deletion_cascades(): void
    {
        [$a, $b] = User::factory()->count(2)->create()->all();
        $connection = $this->connection($a, $b);
        $this->record($connection, 'event-invitation:42:accepted');
        $a->delete();
        $this->assertDatabaseHas('user_trust_connections', ['id' => $connection->id]);
        DB::table('users')->where('id', $a->id)->delete();
        $this->assertDatabaseMissing('user_trust_connections', ['id' => $connection->id]);
        $this->assertDatabaseMissing('user_trust_connection_events', ['connection_id' => $connection->id]);
    }

    public function test_account_anonymization_preserves_trust_history_without_access(): void
    {
        $admin = User::factory()->create([
            'username' => 'trust_admin',
            'password' => 'Secret#pass123',
            'system_role' => UserSystemRoleEnum::SUPERADMIN,
            'status' => UserStatusEnum::CONFIRMED,
        ]);
        $target = User::factory()->create(['username' => 'trust_deleted_user']);
        [$other, $third] = User::factory()->count(2)->create()->all();
        $outgoing = $this->connection($target, $other);
        $incoming = $this->connection($other, $target);
        $unrelated = $this->connection($other, $third);
        $this->record($outgoing, 'event:42');
        $this->record($incoming, 'event:43');
        $this->record($unrelated, 'event:44');
        $unrelated->events()->update(['actor_user_id' => $target->id]);

        $target->delete();
        app(AdminForceDeleteUserHandler::class)->handle(
            $admin, $target->id, $target->username, 'Secret#pass123', 'Проверка удаления доверенных связей.',
        );

        $deleted = User::withTrashed()->findOrFail($target->id);
        $this->assertTrue($deleted->isAnonymized());
        $this->assertDatabaseHas('user_trust_connections', ['id' => $outgoing->id]);
        $this->assertDatabaseHas('user_trust_connections', ['id' => $incoming->id]);
        $this->assertDatabaseHas('user_trust_connection_events', ['connection_id' => $outgoing->id]);
        $this->assertFalse(app(UserConnectionAccessService::class)->allows($deleted, $other));
        $this->assertDatabaseHas('user_trust_connections', ['id' => $unrelated->id]);
        $this->assertDatabaseHas('user_trust_connection_events', [
            'connection_id' => $unrelated->id, 'actor_user_id' => $target->id,
        ]);
    }

    public function test_storage_does_not_activate_privacy_access_yet(): void
    {
        [$a, $b] = User::factory()->count(2)->create()->all();
        $this->connection($a, $b);
        $this->connection($b, $a);
        $access = app(UserConnectionAccessService::class);
        $this->assertFalse($access->allows($a, $b));
        $this->assertFalse($access->allows($b, $a));
        $this->assertSame([], $access->connectedCanonicalIds($a));
    }

    public function test_rollback_refuses_to_drop_existing_history(): void
    {
        [$a, $b] = User::factory()->count(2)->create()->all();
        $connection = $this->connection($a, $b);
        $this->record($connection, 'event-invitation:42:accepted');
        $migration = require database_path('migrations/2026_12_02_163000_create_user_trust_connections.php');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Directed trust history must be preserved.');
        $migration->down();
    }
}
