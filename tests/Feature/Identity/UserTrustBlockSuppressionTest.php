<?php

namespace Tests\Feature\Identity;

use App\Modules\Identity\Application\Services\UserConnectionAccessService;
use App\Modules\Identity\Application\Services\UserTrustConnectionLifecycle;
use App\Modules\Identity\Domain\Enums\UserTrustGrantResult;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Identity\Domain\Models\UserTrustConnection;
use App\Modules\Notification\Application\Services\DirectMessageBlockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use Tests\TestCase;

final class UserTrustBlockSuppressionTest extends TestCase
{
    use RefreshDatabase;

    private function record(User $a, User $b, int $source): UserTrustGrantResult
    {
        return DB::transaction(fn () => app(UserTrustConnectionLifecycle::class)
            ->recordValidatedEventAcceptance($a, $b, $source));
    }

    private function suppress(User $a, User $b): int
    {
        return DB::transaction(fn () => app(UserTrustConnectionLifecycle::class)
            ->recordExistingPersonalBlock($a, $b));
    }

    public function test_confirmed_block_tombstones_both_directions_and_unblock_does_not_restore(): void
    {
        [$a, $b, $c] = User::factory()->count(3)->create()->all();
        $lifecycle = app(UserTrustConnectionLifecycle::class);
        $blocks = app(DirectMessageBlockService::class);
        $this->assertSame(UserTrustGrantResult::Recorded, $this->record($a, $b, 101));
        $this->assertSame(UserTrustGrantResult::Recorded, $this->record($a, $c, 102));
        // The real block service now tombstones both directions atomically.
        $this->assertTrue($blocks->update($a, $b, true));
        $this->assertFalse($blocks->update($a, $b, true));
        $this->assertSame(0, $this->suppress($a, $b));
        $this->assertTrue($blocks->update($a, $b, false));
        $this->assertFalse($lifecycle->inspect($a, $b)->hasBlock);
        foreach ([[$a, $b], [$b, $a]] as [$owner, $trusted]) {
            $facts = $lifecycle->inspect($owner, $trusted);
            $this->assertFalse($facts->hasRecordedConnection);
            $this->assertTrue($facts->hasRemoval);
            $this->assertFalse(app(UserConnectionAccessService::class)->allows($owner, $trusted));
        }
        $this->assertSame(UserTrustGrantResult::Suppressed, $this->record($a, $b, 101));
        $this->assertSame(UserTrustGrantResult::Suppressed, $this->record($a, $b, 103));
        $this->assertTrue($lifecycle->inspect($a, $c)->hasRecordedConnection);
        $this->assertTrue($lifecycle->inspect($c, $a)->hasRecordedConnection);
        $this->assertDatabaseCount('user_trust_connections', 4);
        $this->assertDatabaseCount('user_trust_connection_events', 6);
        $this->assertSame(2, DB::table('user_trust_connection_events')->where('action','removed')->where('actor_user_id',$a->id)->count());
    }

    public function test_historical_alias_block_suppresses_existing_edges_without_overwriting_prior_removal(): void
    {
        [$a, $alias, $b] = User::factory()->count(3)->create()->all();
        $this->record($a, $b, 101);
        $lifecycle = app(UserTrustConnectionLifecycle::class);
        $this->assertTrue($lifecycle->remove($a, $b));
        $old = UserTrustConnection::query()->create(['owner_user_id'=>$alias->id,'trusted_user_id'=>$b->id]);
        DB::table('direct_message_blocks')->insert(['blocker_user_id'=>$alias->id,'blocked_user_id'=>$b->id,'created_at'=>now(),'updated_at'=>now()]);
        $alias->forceFill(['canonical_user_id'=>$a->id])->save();
        $alias->delete();

        $this->assertSame(2, $this->suppress($a, $b));
        $this->assertSame(0, $this->suppress($a, $b));
        $this->assertNotNull($old->fresh()->removed_at);
        $this->assertDatabaseCount('user_trust_connection_events',5);
        $this->assertSame(1, DB::table('user_trust_connection_events')->where('reason','Manual removal by connection owner')->count());
        $this->assertTrue($lifecycle->inspect($a,$b)->hasRemoval);
        $this->assertTrue($lifecycle->inspect($b,$a)->hasRemoval);
    }

    public function test_real_unblock_of_historical_alias_cannot_restore_trust(): void
    {
        [$a, $alias, $b] = User::factory()->count(3)->create()->all();
        $this->assertSame(UserTrustGrantResult::Recorded, $this->record($a, $b, 101));
        $alias->forceFill(['canonical_user_id' => $a->id])->save();
        DB::table('direct_message_blocks')->insert([
            'blocker_user_id' => $alias->id, 'blocked_user_id' => $b->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $alias->delete();

        $blocks = app(DirectMessageBlockService::class);
        $this->assertTrue($blocks->blockedBy($a, $b));
        $this->assertTrue($blocks->blockedBetween($b, $a));
        $this->assertFalse($blocks->blockedBy($b, $a));
        $this->assertTrue($blocks->update($a, $b, false));
        $this->assertFalse($blocks->blockedBetween($a, $b));
        $this->assertFalse($blocks->update($a, $b, false));
        $this->assertDatabaseCount('direct_message_blocks', 0);
        $this->assertDatabaseCount('direct_conversations', 0);
        $this->assertSame(0, UserTrustConnection::query()->whereNull('removed_at')->count());
        $this->assertSame(UserTrustGrantResult::Suppressed, $this->record($a, $b, 102));
    }

    public function test_absent_or_reverse_block_cannot_remove_trust_and_empty_pair_is_not_created(): void
    {
        [$a,$b]=User::factory()->count(2)->create()->all();
        $blocks=app(DirectMessageBlockService::class);
        $blocks->update($b,$a,true);
        $this->assertSame(0,$this->suppress($b,$a));
        $this->assertDatabaseCount('user_trust_connections',0);
        $this->assertDatabaseCount('user_trust_connection_events',0);
        $this->expectException(InvalidArgumentException::class);
        $this->suppress($a,$b);
    }

    public function test_suppression_and_blacklist_roll_back_together(): void
    {
        [$a,$b]=User::factory()->count(2)->create()->all();
        $this->record($a,$b,101);
        $blocks=app(DirectMessageBlockService::class);
        try {
            DB::transaction(function () use ($a,$b,$blocks): void {
                $blocks->update($a,$b,true);
                $this->assertSame(0,$this->suppress($a,$b));
                throw new RuntimeException('rollback suppression');
            });
            $this->fail('Expected rollback.');
        } catch (RuntimeException $exception) {
            $this->assertSame('rollback suppression',$exception->getMessage());
        }
        $this->assertFalse($blocks->blockedBetween($a,$b));
        $this->assertSame(2,UserTrustConnection::query()->whereNull('removed_at')->count());
        $this->assertDatabaseCount('user_trust_connection_events',2);
    }

    public function test_deleted_root_is_unavailable_and_restore_never_resurrects_tombstones(): void
    {
        [$a,$b]=User::factory()->count(2)->create()->all();
        $this->record($a,$b,101);
        $lifecycle=app(UserTrustConnectionLifecycle::class);
        $lifecycle->remove($a,$b);
        $b->delete();
        $this->assertNull($lifecycle->inspect($a,$b));
        $this->assertSame(UserTrustGrantResult::Unavailable,$this->record($a,$b,102));
        $b->restore();
        $this->assertTrue($lifecycle->inspect($a,$b)->hasRemoval);
        $this->assertSame(UserTrustGrantResult::Suppressed,$this->record($a,$b,103));
        // The preexisting independent reverse edge is preserved as storage
        // history. Active trust after restoration remains a policy gate.
        $this->assertTrue($lifecycle->inspect($b,$a)->hasRecordedConnection);
        $this->assertFalse(app(UserConnectionAccessService::class)->allows($b,$a));
    }
}
