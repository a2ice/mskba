<?php

namespace Tests\Feature\Identity;

use App\Modules\Identity\Application\Services\NicknameSuggestionService;
use App\Modules\Identity\Application\Services\UsernameSuggestionService;
use App\Modules\Identity\Domain\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class ReservedUserIdentifiersTest extends TestCase
{
    use RefreshDatabase;

    public function test_soft_delete_does_not_release_login_or_nickname(): void
    {
        $user = User::factory()->create(['username' => 'former_player']);
        $user->forceFill(['nickname' => 'former_guard'])->save();
        $user->delete();

        $suggestions = app(UsernameSuggestionService::class);
        $this->assertFalse($suggestions->isAvailable('FORMER_PLAYER'));
        $this->assertFalse($suggestions->isAvailable('former_guard'));
        $this->assertDatabaseCount('reserved_usernames', 0);
    }

    public function test_hard_delete_reserves_both_public_identifiers_without_user_row(): void
    {
        $user = User::factory()->create(['username' => 'former_player']);
        $user->forceFill(['nickname' => 'former_guard'])->save();
        // Direct deletion here tests only the database invariant, not admin eligibility.
        DB::table('users')->where('id', $user->id)->delete();

        $this->assertDatabaseMissing('users', ['id' => $user->id]);
        $this->assertDatabaseHas('reserved_usernames', ['identifier' => 'former_player']);
        $this->assertDatabaseHas('reserved_usernames', ['identifier' => 'former_guard']);
        $this->assertFalse(app(UsernameSuggestionService::class)->isAvailable('FORMER_PLAYER'));
        $newUser = User::factory()->create(['username' => 'new_player']);
        $this->assertFalse(app(NicknameSuggestionService::class)->isAvailableFor($newUser, 'former_guard'));

        $this->expectException(UniqueConstraintViolationException::class);
        User::factory()->create(['username' => 'FORMER_GUARD']);
    }

    public function test_identifier_reservation_is_rolled_back_with_hard_deletion(): void
    {
        $user = User::factory()->create(['username' => 'rollback_player']);
        DB::beginTransaction();
        try {
            DB::table('users')->where('id', $user->id)->delete();
            $this->assertDatabaseHas('reserved_usernames', ['identifier' => 'rollback_player']);
        } finally {
            DB::rollBack();
        }

        $this->assertDatabaseHas('users', ['id' => $user->id]);
        $this->assertDatabaseMissing('reserved_usernames', ['identifier' => 'rollback_player']);
    }
}
