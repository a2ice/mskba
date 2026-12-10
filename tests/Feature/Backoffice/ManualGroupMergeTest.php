<?php

namespace Tests\Feature\Backoffice;

use App\Filament\Backoffice\Resources\BackofficeUsers\Pages\ListBackofficeUsers;
use App\Filament\Backoffice\Resources\UserDuplicates\Pages\ListUserDuplicates;
use App\Filament\Backoffice\Resources\UserDuplicates\UserDuplicateResource;
use App\Modules\Identity\Application\Services\ManualIdentityGroupMerge;
use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Enums\UserSystemRoleEnum as Role;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Identity\Domain\Models\UserDuplicate;
use App\Modules\Notification\Domain\Models\UserNotification;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Livewire\Livewire;
use Tests\TestCase;

final class ManualGroupMergeTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $name, Role $role = Role::USER, ?string $password = 'FixtureSecret#123'): User
    {
        return User::factory()->create([
            'username' => $name, 'system_role' => $role, 'status' => UserStatusEnum::CONFIRMED,
            'password' => $password, 'is_temporary_password' => false,
        ]);
    }

    private function actor(): User
    {
        $actor = $this->user('staff_fixture', Role::SUPERADMIN);
        $this->actingAs($actor);
        Filament::setCurrentPanel(Filament::getPanel('backoffice'));

        return $actor;
    }

    private function service(): ManualIdentityGroupMerge
    {
        return app(ManualIdentityGroupMerge::class);
    }

    public function test_both_entry_points_open_the_same_comparison_without_merging(): void
    {
        $this->actor();
        $a = $this->user('first_fixture');
        $b = $this->user('second_fixture');
        $ids = [$a->id, $b->id];
        $url = UserDuplicateResource::getUrl('manual-merge', ['users' => $ids], panel: 'backoffice');

        Livewire::test(ListUserDuplicates::class)
            ->callAction('manualMerge', data: ['user_ids' => $ids])
            ->assertHasNoFormErrors()->assertRedirect($url);
        Livewire::test(ListBackofficeUsers::class)
            ->callTableBulkAction('manualMerge', $ids)
            ->assertRedirect($url);
        $this->get($url)->assertOk()->assertSee('first_fixture')->assertSee('second_fixture')
            ->assertDontSee('name="selection"', false);
        $this->get(UserDuplicateResource::getUrl('manual-merge', ['users' => $ids, 'primary' => $a->id], panel: 'backoffice'))
            ->assertOk()->assertSee('name="selection"', false)->assertSee('Итоговый набор контактов');
        $this->assertDatabaseCount('user_duplicates', 0);
        $this->assertNull($b->fresh()->canonical_user_id);
    }

    public function test_manual_group_merges_without_existing_candidates_and_preserves_audit_and_contacts(): void
    {
        $actor = $this->actor();
        $a = $this->user('first_fixture');
        $b = $this->user('second_fixture');
        $c = $this->user('third_fixture');
        $b->contacts()->create(['type' => 'email', 'value' => 'b@example.test', 'verified_at' => now()]);
        $c->contacts()->create(['type' => 'email', 'value' => 'c@example.test', 'verified_at' => now()]);
        $review = $this->service()->review($actor, [$a->id, $b->id, $c->id], $a->id);
        $this->assertCount(2, $review['combined']);
        $token = $this->service()->token($actor, $review);
        Filament::setCurrentPanel(null);

        $this->post(route('backoffice.user-duplicates.manual-merge'), [
            'selection' => $token, 'reason' => 'Manual review fixture', 'confirm_merge' => '1',
        ])->assertRedirect(UserDuplicateResource::getUrl('index', panel: 'backoffice'));

        $this->assertSame($a->id, $b->fresh()->canonical_user_id);
        $this->assertSame($a->id, $c->fresh()->canonical_user_id);
        $this->assertTrue($b->fresh()->isIdentityAuthenticationRevoked());
        $this->assertCount(2, $a->fresh()->identityContactsQuery()->whereNotNull('verified_at')->get());
        $candidates = UserDuplicate::query()->get();
        $this->assertCount(2, $candidates);
        $this->assertSame(1, $candidates->pluck('metadata.manual_merge_group_id')->unique()->count());
        foreach ($candidates as $candidate) {
            $this->assertSame('merged', $candidate->status->value);
            $this->assertSame('Manual review fixture', $candidate->metadata['manual_merge_reason']);
            $this->assertSame($actor->id, $candidate->resolved_by);
        }
    }

    public function test_group_rolls_back_when_a_later_pair_cannot_be_merged(): void
    {
        $actor = $this->actor();
        $a = $this->user('first_fixture', password: null);
        $b = $this->user('second_fixture', password: null);
        $c = $this->user('third_fixture');
        $token = $this->service()->token($actor, $this->service()->review($actor, [$a->id, $b->id, $c->id], $a->id));
        try {
            $this->service()->execute($actor, $token, 'Manual review', true, false);
            $this->fail('Group unexpectedly merged.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('способа входа', $exception->getMessage());
        }
        $this->assertNull($b->fresh()->canonical_user_id);
        $this->assertNull($c->fresh()->canonical_user_id);
        $this->assertFalse($b->fresh()->isIdentityAuthenticationRevoked());
        $this->assertDatabaseCount('user_duplicates', 0);
        $this->assertDatabaseCount('user_duplicate_evidence', 0);
        $this->assertSame(0, UserNotification::query()->where('payload->source', 'identity.merged')->count());
    }

    public function test_preview_becomes_stale_when_contacts_change(): void
    {
        $actor = $this->actor();
        $a = $this->user('first_fixture');
        $b = $this->user('second_fixture');
        $token = $this->service()->token($actor, $this->service()->review($actor, [$a->id, $b->id], $a->id));
        $b->contacts()->create(['type' => 'email', 'value' => 'new@example.test', 'verified_at' => now()]);
        try {
            $this->service()->execute($actor, $token, 'Manual review', true, false);
            $this->fail('Stale preview accepted.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('изменились', $exception->getMessage());
        }
        $this->assertNull($b->fresh()->canonical_user_id);
        $this->assertDatabaseCount('user_duplicates', 0);
    }

    public function test_own_superadmin_is_fixed_as_primary_and_group_checks_password(): void
    {
        $actor = $this->actor();
        $users = collect(range(1, 6))->map(fn (int $i) => $this->user('source_fixture_'.$i));
        $ids = [$actor->id, ...$users->pluck('id')->all()];
        $review = $this->service()->review($actor, $ids);
        $this->assertSame($actor->id, $review['primary']->id);
        $token = $this->service()->token($actor, $review);

        foreach ([null, 'invalid-fixture'] as $password) {
            try {
                $this->service()->execute($actor, $token, 'Manual review', true, true, $password);
                $this->fail('Invalid confirmation accepted.');
            } catch (InvalidArgumentException) {
                $this->assertDatabaseCount('user_duplicates', 0);
            }
        }
        $this->service()->execute($actor, $token, 'Manual review', true, true, 'FixtureSecret#123');
        foreach ($users as $user) {
            $this->assertSame($actor->id, $user->fresh()->canonical_user_id);
        }
        $this->assertSame(Role::SUPERADMIN, $actor->fresh()->system_role);
    }

    public function test_non_superadmin_cannot_access_manual_merge(): void
    {
        $actor = $this->actor();
        $a = $this->user('first_fixture');
        $b = $this->user('second_fixture');
        $token = $this->service()->token($actor, $this->service()->review($actor, [$a->id, $b->id], $a->id));
        $this->actingAs($this->user('admin_fixture', Role::ADMIN));
        $this->get(UserDuplicateResource::getUrl('manual-merge', ['users' => [$a->id, $b->id]], panel: 'backoffice'))->assertForbidden();
        $this->post(route('backoffice.user-duplicates.manual-merge'), ['selection' => $token])->assertForbidden();
    }

    public function test_protected_direction_and_blocked_status_cannot_be_bypassed(): void
    {
        $actor = $this->actor();
        $ordinary = $this->user('ordinary_fixture');
        $other = $this->user('other_admin_fixture', Role::SUPERADMIN);
        $system = $this->user('system_fixture', Role::SYSTEM);
        $blocked = $this->user('blocked_fixture');
        $blocked->forceFill(['status' => UserStatusEnum::BLOCKED])->save();

        foreach ([
            [[$actor->id, $ordinary->id], $ordinary->id],
            [[$other->id, $ordinary->id], $other->id],
            [[$system->id, $ordinary->id], $ordinary->id],
            [[$blocked->id, $ordinary->id], $ordinary->id],
        ] as [$ids, $primaryId]) {
            try {
                $this->service()->review($actor, $ids, $primaryId);
                $this->fail('Invalid group accepted.');
            } catch (InvalidArgumentException) {
                $this->assertDatabaseCount('user_duplicates', 0);
            }
        }
        $this->assertNull($ordinary->fresh()->canonical_user_id);
    }

    public function test_confirmation_cannot_be_replayed_or_used_by_another_superadmin(): void
    {
        $actor = $this->actor();
        $a = $this->user('first_fixture');
        $b = $this->user('second_fixture');
        $other = $this->user('other_admin_fixture', Role::SUPERADMIN);
        $token = $this->service()->token($actor, $this->service()->review($actor, [$a->id, $b->id], $a->id));
        try {
            $this->service()->execute($other, $token, 'Manual review', true, false);
            $this->fail('Another actor reused preview.');
        } catch (InvalidArgumentException) {
            $this->assertNull($b->fresh()->canonical_user_id);
        }
        $this->service()->execute($actor, $token, 'Manual review', true, false);
        try {
            $this->service()->execute($actor, $token, 'Manual review', true, false);
            $this->fail('Completed group replayed.');
        } catch (InvalidArgumentException) {
            $this->assertDatabaseCount('user_duplicates', 1);
            $this->assertSame(1, UserNotification::query()->where('payload->source', 'identity.merged')->count());
        }
    }
}
