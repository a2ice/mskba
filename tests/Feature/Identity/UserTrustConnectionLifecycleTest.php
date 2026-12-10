<?php

namespace Tests\Feature\Identity;

use App\Modules\Identity\Application\Services\UserConnectionAccessService;
use App\Modules\Identity\Application\Services\UserDuplicateDetector;
use App\Modules\Identity\Application\Services\UserTrustConnectionLifecycle;
use App\Modules\Identity\Application\UseCases\ResolveUserDuplicateHandler;
use App\Modules\Identity\Domain\Enums\UserDuplicateEvidenceTypeEnum;
use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Enums\UserSystemRoleEnum;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Identity\Domain\Models\UserTrustConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use Tests\TestCase;

final class UserTrustConnectionLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private function edge(User $owner, User $trusted, bool $removed = false): UserTrustConnection
    {
        return UserTrustConnection::query()->create([
            'owner_user_id' => $owner->id,
            'trusted_user_id' => $trusted->id,
            'removed_at' => $removed ? now() : null,
        ]);
    }

    private function block(User $owner, User $trusted): void
    {
        DB::table('direct_message_blocks')->insert([
            'blocker_user_id' => $owner->id,
            'blocked_user_id' => $trusted->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_snapshot_is_directional_and_does_not_grant_privacy_access(): void
    {
        [$a, $b] = User::factory()->count(2)->create()->all();
        $this->edge($a, $b);
        $service = app(UserTrustConnectionLifecycle::class);
        $this->assertTrue($service->inspect($a, $b)->hasRecordedConnection);
        $this->assertFalse($service->inspect($b, $a)->hasRecordedConnection);
        $this->assertFalse(app(UserConnectionAccessService::class)->allows($a, $b));
        $this->assertDatabaseCount('user_trust_connection_events', 0);
    }

    public function test_real_identity_merge_preserves_old_block_and_removal_evidence(): void
    {
        [$root, $alias, $other] = User::factory()->count(3)->create()->all();
        $root->forceFill(['username' => 'canonical_fixture', 'password' => 'Fixture#Pass123'])->save();
        $this->edge($root, $other);
        $this->edge($alias, $other, true);
        $this->block($other, $alias);
        $admin = User::factory()->create([
            'status' => UserStatusEnum::CONFIRMED,
            'system_role' => UserSystemRoleEnum::SUPERADMIN,
        ]);
        $candidate = app(UserDuplicateDetector::class)->observeEvidence(
            first: $root,
            second: $alias,
            type: UserDuplicateEvidenceTypeEnum::MANUAL,
            normalizedValue: "{$root->id}|{$alias->id}",
        );
        $this->assertNotNull($candidate);
        app(ResolveUserDuplicateHandler::class)->merge($candidate, $root->id, $admin);

        // Deliberately pass the pre-merge alias instance.
        $service = app(UserTrustConnectionLifecycle::class);
        $facts = $service->inspect($alias, $other);
        $this->assertSame($root->id, $facts->ownerId);
        $this->assertTrue($facts->hasRecordedConnection);
        $this->assertTrue($facts->hasRemoval);
        $this->assertTrue($facts->hasBlock);
        $this->assertTrue($service->inspect($other, $root)->hasBlock);
        $this->assertNull($service->inspect($root, $alias));
    }

    public function test_removal_keeps_both_provenance_and_reverse_direction_and_is_idempotent(): void
    {
        [$root, $alias, $other] = User::factory()->count(3)->create()->all();
        $alias->forceFill(['canonical_user_id' => $root->id])->save();
        $first = $this->edge($root, $other);
        $second = $this->edge($alias, $other);
        $reverse = $this->edge($other, $alias);
        $first->events()->create([
            'actor_user_id' => $root->id,
            'action' => 'granted',
            'event_key' => 'event:42',
            'source_type' => 'event_invitation',
            'source_id' => 42,
            'reason' => 'Acceptance',
            'occurred_at' => now(),
        ]);
        $service = app(UserTrustConnectionLifecycle::class);
        $this->assertTrue($service->remove($alias, $other));
        $this->assertFalse($service->remove($root, $other));
        $this->assertNotNull($first->fresh()->removed_at);
        $this->assertNotNull($second->fresh()->removed_at);
        $this->assertNull($reverse->fresh()->removed_at);
        $this->assertSame(2, $first->events()->count());
        $this->assertSame(1, $second->events()->count());
        $this->assertDatabaseHas('user_trust_connection_events', [
            'connection_id' => $first->id, 'action' => 'removed', 'actor_user_id' => $root->id,
        ]);
        $this->assertTrue($service->inspect($root, $other)->hasRemoval);
        $this->assertFalse($service->inspect($root, $other)->hasRecordedConnection);
    }

    public function test_historical_soft_deleted_alias_still_carries_suppression_evidence(): void
    {
        [$root, $alias, $other] = User::factory()->count(3)->create()->all();
        $alias->forceFill(['canonical_user_id' => $root->id])->save();
        $this->edge($alias, $other, true);
        $this->block($alias, $other);
        $alias->delete();
        $service = app(UserTrustConnectionLifecycle::class);
        $this->assertTrue($service->inspect($root, $other)->hasRemoval);
        $this->assertTrue($service->inspect($root, $other)->hasBlock);
        $this->assertNull($service->inspect($alias, $other));
    }

    public function test_blocked_or_deleted_root_does_not_become_a_new_identity(): void
    {
        [$root, $alias, $other] = User::factory()->count(3)->create()->all();
        $alias->forceFill(['canonical_user_id' => $root->id])->save();
        $edge = $this->edge($root, $other);
        $root->forceFill(['status' => UserStatusEnum::BLOCKED])->save();
        $service = app(UserTrustConnectionLifecycle::class);
        $this->assertTrue($service->inspect($alias, $other)->hasBlock);
        try {
            $service->remove($alias, $other);
            $this->fail('Blocked owner must not mutate trust.');
        } catch (InvalidArgumentException) {
            $this->assertNull($edge->fresh()->removed_at);
        }
        $root->delete();
        $this->assertNull($service->inspect($alias, $other));
    }

    public function test_absent_pair_does_not_create_history_and_remove_rolls_back_with_transaction(): void
    {
        [$a, $b] = User::factory()->count(2)->create()->all();
        $service = app(UserTrustConnectionLifecycle::class);
        $this->assertFalse($service->remove($a, $b));
        $this->assertDatabaseCount('user_trust_connections', 0);
        $edge = $this->edge($a, $b);
        try {
            DB::transaction(function () use ($service, $a, $b): void {
                $this->assertTrue($service->remove($a, $b));
                throw new RuntimeException('rollback test');
            });
            $this->fail('Expected rollback.');
        } catch (RuntimeException $exception) {
            $this->assertSame('rollback test', $exception->getMessage());
        }
        $this->assertNull($edge->fresh()->removed_at);
        $this->assertDatabaseCount('user_trust_connection_events', 0);
    }
}
