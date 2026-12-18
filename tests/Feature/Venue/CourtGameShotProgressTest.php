<?php

namespace Tests\Feature\Venue;

use App\Modules\Identity\Domain\Models\User;
use App\Modules\Venue\Application\Services\CourtGamePlayerData;
use App\Modules\Venue\Domain\Enums\VenueStatusEnum;
use App\Modules\Venue\Domain\Enums\VenueTypeEnum;
use App\Modules\Venue\Domain\Models\Venue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class CourtGameShotProgressTest extends TestCase
{
    use RefreshDatabase;

    public function test_virtual_shot_progress_is_persistent_separate_and_idempotent(): void
    {
        $venue = Venue::factory()->create(['type' => VenueTypeEnum::SPORTS_HALL,
            'status' => VenueStatusEnum::CONFIRMED, 'is_published' => true]);
        $court = $venue->primaryCourt()->firstOrFail();
        $url = route('court-games.shots', $court->id);
        $user = User::factory()->create();
        $other = User::factory()->create();
        $attempt = fn ($kind, $made, $cap = 950) => ['id' => (string) Str::uuid(),
            'kind' => $kind, 'made' => $made, 'cap' => $cap];
        $made = $attempt('three', true);
        $this->postJson($url, ['attempts' => [$made]])->assertForbidden();
        $this->actingAs($user)->postJson($url, ['attempts' => [$made]])
            ->assertOk()->assertJsonPath('skills.three', 5.1)->assertJsonPath('skills.mid', 5)
            ->assertJsonPath('skills.freeThrow', 5);
        $this->postJson($url, ['attempts' => [$made]])->assertOk()->assertJsonPath('skills.three', 5.1);
        $misses = array_map(fn () => $attempt('three', false), range(1, 10));
        $this->postJson($url, ['attempts' => $misses])->assertOk()->assertJsonPath('skills.three', 5);
        $this->postJson($url, ['attempts' => [$attempt('three', true, 700), $attempt('mid', true), $attempt('freeThrow', false)]])
            ->assertOk()->assertJsonPath('skills.three', 5.136)->assertJsonPath('skills.mid', 5.09)
            ->assertJsonPath('skills.freeThrow', 5);
        $this->postJson($url, ['attempts' => [$attempt('three', false, 700)]])
            ->assertOk()->assertJsonPath('skills.three', 5.129);
        $this->postJson($url, ['attempts' => [$attempt('mid', true, 700)]])->assertStatus(422);
        $this->assertEquals(5.129, app(CourtGamePlayerData::class)->forViewer($user->fresh())['skills']['three']);
        $this->assertNull($user->fresh()->playerObjectiveAssessment);
        $this->assertEquals(5, app(CourtGamePlayerData::class)->forViewer($other)['skills']['three']);

        DB::table('virtual_court_shot_progress')->where('user_id', $user->id)->update(['mid' => 9990, 'free_throw' => 5]);
        $this->postJson($url, ['attempts' => [$attempt('mid', true), $attempt('freeThrow', false)]])
            ->assertOk()->assertJsonPath('skills.mid', 9.99)->assertJsonPath('skills.freeThrow', 0.005);
    }
}
