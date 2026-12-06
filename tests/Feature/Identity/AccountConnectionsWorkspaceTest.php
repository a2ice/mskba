<?php

namespace Tests\Feature\Identity;

use App\Modules\Identity\Application\Services\RecordedTrustDirectory;
use App\Modules\Identity\Application\Services\UserConnectionAccessService;
use App\Modules\Identity\Domain\Enums\UserPrivacySettingTypeEnum;
use App\Modules\Identity\Domain\Enums\UserPrivacyVisibilityEnum;
use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Identity\Domain\Models\UserTrustConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class AccountConnectionsWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    private function user(): User
    {
        return User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
    }

    private function edge(User $owner, User $peer, bool $removed = false): UserTrustConnection
    {
        return UserTrustConnection::query()->create([
            'owner_user_id' => $owner->id, 'trusted_user_id' => $peer->id,
            'removed_at' => $removed ? now() : null,
        ]);
    }

    public function test_directory_deduplicates_aliases_and_has_inverse_direction_parity(): void
    {
        [$owner, $peer, $alias, $other] = [$this->user(), $this->user(), $this->user(), $this->user()];
        $alias->forceFill(['canonical_user_id' => $peer->id])->save();
        $this->edge($owner, $peer);
        $this->edge($owner, $alias);
        $this->edge($other, $owner);
        $alias->delete();

        $directory = app(RecordedTrustDirectory::class);
        $this->assertSame([$peer->id], $directory->peers($owner)->pluck('id')->all());
        $this->assertSame([$owner->id], $directory->peers($peer, true)->pluck('id')->all());
        $this->assertSame([$other->id], $directory->peers($owner, true)->pluck('id')->all());
        $this->assertSame([], $directory->peers($peer)->pluck('id')->all());
        $this->assertFalse(app(UserConnectionAccessService::class)->allows($owner, $peer));

        UserTrustConnection::query()->where('trusted_user_id', $alias->id)->update(['removed_at' => now()]);
        $this->assertSame([], $directory->peers($owner)->pluck('id')->all());
        $this->assertSame([], $directory->peers($peer, true)->pluck('id')->all());
    }

    public function test_historical_alias_block_and_unavailable_root_are_excluded(): void
    {
        [$owner, $peer, $alias, $deleted] = [$this->user(), $this->user(), $this->user(), $this->user()];
        $alias->forceFill(['canonical_user_id' => $peer->id])->save();
        $this->edge($owner, $peer);
        $this->edge($peer, $owner);
        $this->edge($owner, $deleted);
        $deleted->delete();
        DB::table('direct_message_blocks')->insert([
            'blocker_user_id' => $alias->id, 'blocked_user_id' => $owner->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $alias->delete();

        $directory = app(RecordedTrustDirectory::class);
        $this->assertSame([], $directory->peers($owner)->pluck('id')->all());
        $this->assertSame([], $directory->peers($owner, true)->pluck('id')->all());
        $this->assertSame([], $directory->peers($peer)->pluck('id')->all());
    }

    public function test_workspace_only_removes_own_direction_and_preserves_private_profile(): void
    {
        config()->set('features.invitations.connections_workspace', true);
        [$owner, $peer, $outsider] = [$this->user(), $this->user(), $this->user()];
        $peer->forceFill(['username' => 'private_friend_fixture', 'nickname' => 'Hidden friend fixture'])->save();
        $peer->privacySettings()->updateOrCreate(['type' => UserPrivacySettingTypeEnum::DISCOVERABILITY->value],
            ['visibility' => UserPrivacyVisibilityEnum::NOBODY->value]);
        $own = $this->edge($owner, $peer);
        $reverse = $this->edge($peer, $owner);
        $index = route('account.connections');
        $remove = route('account.connections.remove', $peer->id);

        $this->actingAs($outsider)->get($index)->assertOk()->assertDontSee($remove);
        $this->delete($remove)->assertNotFound();
        $this->actingAs($owner)->get($index)->assertOk()->assertSee('Пользователь недоступен')
            ->assertDontSee('Hidden friend fixture')->assertDontSee('private_friend_fixture')
            ->assertSee($remove);
        $this->delete($remove)->assertRedirect($index);
        $this->assertNotNull($own->fresh()->removed_at);
        $this->assertNull($reverse->fresh()->removed_at);
        $this->assertSame(1, $own->events()->where('action', 'removed')->count());
        $this->get($index)->assertOk()->assertDontSee($remove);
        $this->delete($remove)->assertNotFound();
        $this->assertSame(1, $own->events()->where('action', 'removed')->count());
        config()->set('features.invitations.connections_workspace', false);
        $this->get($index)->assertNotFound();
    }
}
