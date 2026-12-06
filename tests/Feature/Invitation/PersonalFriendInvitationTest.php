<?php

namespace Tests\Feature\Invitation;

use App\Modules\Identity\Application\Services\UserConnectionAccessService;
use App\Modules\Identity\Application\Services\UserTrustConnectionLifecycle;
use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Identity\Domain\Models\UserTrustConnection;
use App\Modules\Invitation\Application\Services\PersonalFriendInvitationService;
use App\Modules\Invitation\Domain\Models\AccountInvitation;
use App\Modules\Notification\Application\Services\DirectMessageBlockService;
use App\Modules\Notification\Domain\Models\UserNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class PersonalFriendInvitationTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        config()->set('features.invitations.personal_friends', true);
        $first = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
        $second = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
        $third = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);

        return [$first, $second, $third, app(PersonalFriendInvitationService::class)];
    }

    public function test_explicit_friend_acceptance_creates_mutual_provenance_without_access_or_contracts(): void
    {
        [$first, $second, $outsider, $service] = $this->fixture();
        $contractCount = DB::table('contracts')->count();
        $this->actingAs($first)->post(route('account.invitations.friends.store'), ['user_id' => $second->id])
            ->assertRedirect();
        $record = AccountInvitation::query()->personalFriend()->sole();
        $this->assertNull($record->scope_id);
        $this->assertSame('sent', $record->progress);
        $notice = UserNotification::query()->where('user_id', $second->id)
            ->where('payload->source', 'personal.friend.invitation.created')->sole();
        $detail = route('account.invitations.show', $record->public_id);
        $response = route('account.invitations.respond', $record->public_id);
        $this->assertSame(route('account.invitations.show', $record->public_id, absolute: false), $notice->action_url);
        $this->assertDatabaseCount('user_trust_connections', 0);
        $this->actingAs($outsider)->get($detail)->assertNotFound();
        $this->post($response, ['decision' => 'accept', 'friend_acknowledged' => 1])->assertNotFound();
        $this->actingAs($second)->post(route('account.invitations.friends.store'), ['user_id' => $first->id])->assertStatus(409);
        $this->get($detail)->assertOk()->assertSee('Друзья');
        $this->post($response, ['decision' => 'interested'])->assertRedirect($detail);
        $this->assertDatabaseCount('user_trust_connections', 0);
        $this->post($response, ['decision' => 'accept'])->assertSessionHasErrors('friend_acknowledged');
        $this->post($response, ['decision' => 'accept', 'friend_acknowledged' => 1])->assertRedirect($detail);
        $this->assertSame('completed', $record->fresh()->status);
        $this->assertDatabaseCount('user_trust_connections', 2);
        $this->assertSame(2, DB::table('user_trust_connection_events')->where('source_type', 'personal_invitation')
            ->where('source_id', $record->id)->count());
        $this->assertFalse(app(UserConnectionAccessService::class)->allows($first, $second));
        $this->assertSame($contractCount, DB::table('contracts')->count());
        $this->post($response, ['decision' => 'accept'])->assertRedirect($detail);
        $this->assertSame(1, $record->events()->where('event', 'accepted')->count());
        $this->assertDatabaseCount('user_trust_connection_events', 2);

        app(UserTrustConnectionLifecycle::class)->remove($first, $second);
        $this->post($response, ['decision' => 'accept'])->assertRedirect($detail);
        $this->assertFalse($service->canInvite($first, $second));
        $this->assertNotNull(UserTrustConnection::query()->where('owner_user_id', $first->id)->sole()->removed_at);
        $this->assertNull(UserTrustConnection::query()->where('owner_user_id', $second->id)->sole()->removed_at);
    }

    public function test_block_and_unblock_suppress_both_directions_even_for_historical_alias(): void
    {
        [$first, $second, $third, $service] = $this->fixture();
        $record = $service->issue($first, $second);
        $service->respond($record, $second, 'accept');
        $alias = User::factory()->create(['status' => UserStatusEnum::CONFIRMED, 'canonical_user_id' => $first->id]);
        DB::table('direct_message_blocks')->insert([
            'blocker_user_id' => $alias->id, 'blocked_user_id' => $second->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $alias->delete();
        $blocks = app(DirectMessageBlockService::class);
        $this->assertTrue($blocks->blockedBy($first, $second));
        $this->assertTrue($blocks->blockedBetween($second, $first));
        $this->assertTrue($blocks->update($first, $second, false));
        $this->assertFalse($blocks->blockedBetween($first, $second));
        $this->assertSame(0, UserTrustConnection::query()->whereNull('removed_at')->count());
        $this->assertSame(2, DB::table('user_trust_connection_events')->where('action', 'removed')->count());
        $this->assertFalse($service->canInvite($first, $second));
        $this->assertTrue($blocks->update($first, $second, true));
        $this->assertFalse($blocks->update($first, $second, true));
        $this->assertTrue($blocks->update($first, $second, false));
        $this->assertSame(2, DB::table('user_trust_connection_events')->where('action', 'removed')->count());
        $this->assertSame(0, UserTrustConnection::query()->whereNull('removed_at')->count());
        $service->respond($record->fresh(), $second, 'accept');
        $this->assertSame(0, UserTrustConnection::query()->whereNull('removed_at')->count());

        $pending = $service->issue($first, $third);
        $blocks->update($third, $first, true);
        $this->actingAs($third)->post(route('account.invitations.respond', $pending->public_id),
            ['decision' => 'accept', 'friend_acknowledged' => 1])->assertForbidden();
        $this->assertNull($pending->fresh()->accepted_user_id);
        $this->assertDatabaseCount('user_trust_connections', 2);
    }

    public function test_decline_and_revoke_do_not_grant_connection(): void
    {
        [$first, $second, $third, $service] = $this->fixture();
        $record = $service->issue($first, $second);
        $this->assertSame('declined', $service->respond($record, $second, 'decline')->status);
        $record = $service->issue($first, $third);
        $service->revoke($record, $first);
        $this->actingAs($third)->post(route('account.invitations.respond', $record->public_id),
            ['decision' => 'accept', 'friend_acknowledged' => 1])->assertStatus(410);
        $this->assertDatabaseCount('user_trust_connections', 0);
        config()->set('features.invitations.personal_friends', false);
        $this->get(route('account.invitations.show', $record->public_id))->assertNotFound();
    }
}
