<?php

namespace Tests\Feature\Identity;

use App\Modules\Identity\Application\Services\UserConnectionAccessService;
use App\Modules\Identity\Application\Services\UserTrustConnectionLifecycle;
use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Enums\UserTrustGrantResult;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Identity\Domain\Models\UserTrustConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use Tests\TestCase;

final class UserTrustEventAcceptanceStorageTest extends TestCase
{
    use RefreshDatabase;

    private function record(User $organizer, User $acceptingUser, int $source): UserTrustGrantResult
    {
        // Synthetic validated-source boundary; no real invitation or access activation.
        return DB::transaction(fn () => app(UserTrustConnectionLifecycle::class)
            ->recordValidatedEventAcceptance($organizer, $acceptingUser, $source));
    }

    public function test_records_both_directions_once_and_preserves_additional_sources_without_granting_access(): void
    {
        [$a, $b] = User::factory()->count(2)->create()->all();
        $this->assertSame(UserTrustGrantResult::Recorded, $this->record($a, $b, 101));
        $this->assertSame(UserTrustGrantResult::AlreadyRecorded, $this->record($a, $b, 101));
        $this->assertDatabaseCount('user_trust_connections', 2);
        $this->assertDatabaseCount('user_trust_connection_events', 2);
        $this->assertSame(UserTrustGrantResult::Recorded, $this->record($a, $b, 102));
        $this->assertDatabaseCount('user_trust_connections', 2);
        $this->assertDatabaseCount('user_trust_connection_events', 4);
        foreach ([[$a,$b],[$b,$a]] as [$owner,$trusted]) {
            $edge = UserTrustConnection::query()->where('owner_user_id',$owner->id)->where('trusted_user_id',$trusted->id)->sole();
            $this->assertSame([101,102], $edge->events()->orderBy('source_id')->pluck('source_id')->map(fn ($id) => (int) $id)->all());
            $this->assertSame(2,$edge->events()->where('actor_user_id',$b->id)->count());
            $this->assertFalse(app(UserConnectionAccessService::class)->allows($owner,$trusted));
        }
    }

    public function test_removed_direction_suppresses_retry_and_fresh_source_without_altering_reverse(): void
    {
        [$a,$b] = User::factory()->count(2)->create()->all();
        $this->record($a,$b,101);
        $lifecycle=app(UserTrustConnectionLifecycle::class);
        $this->assertTrue($lifecycle->remove($a,$b));
        $this->assertSame(UserTrustGrantResult::Suppressed,$this->record($a,$b,101));
        $this->assertSame(UserTrustGrantResult::Suppressed,$this->record($a,$b,102));
        $this->assertTrue($lifecycle->inspect($a,$b)->hasRemoval);
        $this->assertTrue($lifecycle->inspect($b,$a)->hasRecordedConnection);
        $this->assertDatabaseCount('user_trust_connection_events',3);
    }

    public function test_alias_block_and_unavailable_identity_fail_closed(): void
    {
        [$a,$alias,$b]=User::factory()->count(3)->create()->all();
        $alias->forceFill(['canonical_user_id'=>$a->id])->save();
        DB::table('direct_message_blocks')->insert(['blocker_user_id'=>$b->id,'blocked_user_id'=>$alias->id,'created_at'=>now(),'updated_at'=>now()]);
        $this->assertSame(UserTrustGrantResult::Suppressed,$this->record($a,$b,101));
        $this->assertSame(UserTrustGrantResult::Unavailable,$this->record($a,$alias,102));
        $b->forceFill(['status'=>UserStatusEnum::BLOCKED])->save();
        $this->assertSame(UserTrustGrantResult::Suppressed,$this->record($a,$b,103));
        $b->delete();
        $this->assertSame(UserTrustGrantResult::Unavailable,$this->record($a,$b,104));
        $this->assertDatabaseCount('user_trust_connections',0);
        $this->assertDatabaseCount('user_trust_connection_events',0);
    }

    public function test_alias_edge_reused_and_source_cannot_be_reassigned(): void
    {
        [$a,$alias,$b,$c]=User::factory()->count(4)->create()->all();
        $old=UserTrustConnection::query()->create(['owner_user_id'=>$alias->id,'trusted_user_id'=>$b->id]);
        $alias->forceFill(['canonical_user_id'=>$a->id])->save();
        $this->assertSame(UserTrustGrantResult::Recorded,$this->record($a,$b,101));
        $this->assertSame(UserTrustGrantResult::AlreadyRecorded,$this->record($alias,$b,101));
        $this->assertSame(UserTrustGrantResult::ConflictingSource,$this->record($a,$c,101));
        $this->assertDatabaseCount('user_trust_connections',2);
        $this->assertSame(1,$old->events()->count());
        $this->assertDatabaseCount('user_trust_connection_events',2);
    }

    public function test_anonymized_identity_never_authorizes_recording_or_snapshot(): void
    {
        [$a, $b] = User::factory()->count(2)->create()->all();
        $b->forceFill(['anonymized_at' => now()])->save();
        $this->assertSame(UserTrustGrantResult::Unavailable, $this->record($a, $b, 101));
        $this->assertNull(app(UserTrustConnectionLifecycle::class)->inspect($a, $b));
        $this->assertTrue(app(\App\Modules\Notification\Application\Services\DirectMessageBlockService::class)->blockedBetween($a, $b));
        $this->assertDatabaseCount('user_trust_connections', 0);
    }

    public function test_partial_source_is_not_silently_repaired(): void
    {
        [$a,$b]=User::factory()->count(2)->create()->all();
        $edge=UserTrustConnection::query()->create(['owner_user_id'=>$a->id,'trusted_user_id'=>$b->id]);
        $edge->events()->create(['actor_user_id'=>$b->id,'action'=>'granted','event_key'=>'legacy:101','source_type'=>'event_invitation','source_id'=>101,'reason'=>'Fixture','occurred_at'=>now()]);
        $this->assertSame(UserTrustGrantResult::ConflictingSource,$this->record($a,$b,101));
        $this->assertDatabaseCount('user_trust_connections',1);
        $this->assertDatabaseCount('user_trust_connection_events',1);
    }

    public function test_outer_rollback_preserves_atomicity_and_invalid_source_is_rejected(): void
    {
        [$a,$b]=User::factory()->count(2)->create()->all();
        try {
            DB::transaction(function () use ($a,$b): void {
                $this->assertSame(UserTrustGrantResult::Recorded,$this->record($a,$b,101));
                throw new RuntimeException('rollback fixture');
            });
            $this->fail('Expected rollback.');
        } catch (RuntimeException $exception) {
            $this->assertSame('rollback fixture',$exception->getMessage());
        }
        $this->assertDatabaseCount('user_trust_connections',0);
        $this->assertDatabaseCount('user_trust_connection_events',0);
        $this->expectException(InvalidArgumentException::class);
        $this->record($a,$b,0);
    }
}
