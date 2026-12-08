<?php

namespace Tests\Feature\Event;

use App\Modules\Event\Application\Services\GameHistoricalCorrectionService;
use App\Modules\Event\Domain\Enums\EventStatusEnum;
use App\Modules\Event\Domain\Enums\EventTypeEnum;
use App\Modules\Event\Domain\Enums\GameLineupRoleEnum;
use App\Modules\Event\Domain\Enums\GameRosterStatusEnum;
use App\Modules\Event\Domain\Enums\GameScoringTypeEnum;
use App\Modules\Event\Domain\Enums\GameStatisticsModeEnum;
use App\Modules\Event\Domain\Enums\GameStatisticsStatusEnum;
use App\Modules\Event\Domain\Enums\GameStatusEnum;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Event\Domain\Models\Game;
use App\Modules\Event\Domain\Models\GamePlayerStatistic;
use App\Modules\Identity\Application\Services\CurrentActorResolver;
use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Invitation\Application\Services\EventAttendanceInvitationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class GameHistoricalCorrectionTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        config()->set('features.invitations.historical_game_corrections', true);
        config()->set('features.invitations.event_trust_recording', false);
        $owner = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
        $player = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
        $actor = app(CurrentActorResolver::class)->resolve($owner, null);
        $event = Event::factory()->create([
            'organizer_actor_id' => $actor->id, 'type' => EventTypeEnum::TRAINING,
            'status' => EventStatusEnum::COMPLETED,
            'starts_at' => now()->subHours(3), 'ends_at' => now()->subHour(),
        ]);
        $game = Game::query()->create([
            'event_id' => $event->id, 'created_by_actor_id' => $actor->id,
            'status' => GameStatusEnum::COMPLETED,
            'statistics_status' => GameStatisticsStatusEnum::CONFIRMED,
            'statistics_mode' => GameStatisticsModeEnum::FULL,
            'scoring_type' => GameScoringTypeEnum::BASKETBALL,
            'side_a_size' => 1, 'side_b_size' => 1,
            'actual_started_at' => now()->subHours(2), 'actual_ended_at' => now()->subHour(),
            'completed_at' => now()->subHour(), 'completed_by_actor_id' => $actor->id,
            'statistics_confirmed_at' => now()->subHour(), 'statistics_confirmed_by_actor_id' => $actor->id,
        ]);
        foreach (['A' => 10, 'B' => 8] as $slot => $score) {
            $side = $game->sides()->create(['slot' => $slot, 'display_name' => 'Side '.$slot, 'score' => $score]);
            $starter = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
            $game->rosterEntries()->create([
                'user_id' => $starter->id, 'game_side_id' => $side->id,
                'status' => GameRosterStatusEnum::PLAYED, 'lineup_role' => GameLineupRoleEnum::STARTER,
            ]);
            $game->playerStatistics()->create([
                'user_id' => $starter->id, 'game_side_id' => $side->id,
                'close_made' => 2, 'close_attempted' => 3,
            ]);
        }
        $attendance = app(EventAttendanceInvitationService::class);
        [$source] = $attendance->issue($event, $owner);
        $attendance->accept($source, $player);

        return [$game->fresh(), $actor, $source->fresh(), $player, app(GameHistoricalCorrectionService::class)];
    }

    public function test_unknown_statistics_remain_unknown_and_original_result_is_preserved(): void
    {
        [$game, $actor, $source, $player, $service] = $this->fixture();
        $version = (int) $game->statistics_version;
        $completed = $game->completed_at;
        $correction = $service->propose($game, $actor, $source, 'B', 'Player actually came off the bench');
        $this->assertSame('pending', $correction->status);
        $this->assertSame(2, $game->rosterEntries()->count());
        $this->assertSame(2, $game->playerStatistics()->count());
        $applied = $service->decide($game, $actor, $correction->id, true);
        $this->assertSame('applied', $applied->status);
        $this->assertSame($actor->id, $applied->confirmed_by_actor_id);
        $this->assertCount(2, $applied->before_snapshot['roster']);
        $this->assertCount(3, $applied->after_snapshot['roster']);
        $this->assertCount(2, $applied->after_snapshot['statistics']);
        $entry = $game->rosterEntries()->where('user_id', $player->id)->sole();
        $this->assertSame(GameRosterStatusEnum::PLAYED, $entry->status);
        $this->assertSame(GameLineupRoleEnum::BENCH, $entry->lineup_role);
        $this->assertSame('B', $entry->gameSide->slot);
        $this->assertSame([10, 8], $game->sides()->orderBy('slot')->pluck('score')->map(fn ($v) => (int) $v)->all());
        $this->assertSame(GameStatusEnum::COMPLETED, $game->fresh()->status);
        $this->assertSame(GameStatisticsStatusEnum::CONFIRMED, $game->fresh()->statistics_status);
        $this->assertTrue($completed->equalTo($game->fresh()->completed_at));
        $this->assertSame($version + 1, (int) $game->fresh()->statistics_version);
        $service->decide($game, $actor, $correction->id, true);
        $this->assertSame(3, $game->rosterEntries()->count());
        $this->assertSame($version + 1, (int) $game->fresh()->statistics_version);
    }

    public function test_known_statistics_require_explicit_fields_and_must_not_exceed_score(): void
    {
        [$game, $actor, $source, $player, $service] = $this->fixture();
        $stats = array_fill_keys(GamePlayerStatistic::COUNTING_FIELDS, 0);
        $tooMany = array_replace($stats, ['close_made' => 5, 'close_attempted' => 5]);
        try {
            $service->propose($game, $actor, $source, 'A', 'Invalid score', $tooMany);
            $this->fail('Must reject a score overflow');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('statistics', $exception->errors());
        }
        $this->assertDatabaseCount('game_historical_corrections', 0);
        $stats = array_replace($stats, ['close_made' => 1, 'close_attempted' => 2, 'minutes' => 7]);
        $correction = $service->propose($game, $actor, $source, 'A', 'Verified box score', $stats);
        $service->decide($game, $actor, $correction->id, true);
        $row = $game->playerStatistics()->where('user_id', $player->id)->sole();
        $this->assertSame(7, $row->minutes);
        $this->assertSame(1, $row->close_made);
        $this->assertSame(3, $game->playerStatistics()->count());
    }

    public function test_stale_snapshot_and_rejection_leave_original_game_unchanged(): void
    {
        [$game, $actor, $source, $player, $service] = $this->fixture();
        $correction = $service->propose($game, $actor, $source, 'A', 'Historical addition');
        $game->increment('statistics_version');
        try {
            $service->decide($game, $actor, $correction->id, true);
            $this->fail('Must reject stale base');
        } catch (HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
        $this->assertSame('pending', $correction->fresh()->status);
        $this->assertSame('rejected', $service->decide($game, $actor, $correction->id, false)->status);
        $this->assertSame(2, $game->rosterEntries()->count());
        $this->assertSame(2, $game->playerStatistics()->count());
    }

    public function test_management_page_proposes_and_confirms_only_within_own_event(): void
    {
        [$game, $actor, $source, $player] = $this->fixture();
        config()->set('features.invitations.event_attendance', true);
        $event = $game->event;
        $params = [$event->routeIdentifier(), $game->id];
        $url = route('events.games.historical-corrections.index', $params);
        $owner = $actor->user;
        $this->actingAs($owner)->get(route('events.attendance-invitations.index', $event->routeIdentifier()))
            ->assertOk()->assertSee($url);
        $this->get($url)->assertOk()->assertSee('История корректировок');
        $this->post(route('events.games.historical-corrections.store', $params), [
            'invitation_id' => $source->id, 'slot' => 'A', 'reason' => 'Фактическая замена',
            'statistics_mode' => 'unknown',
        ])->assertRedirect($url);
        $correction = \App\Modules\Event\Domain\Models\GameHistoricalCorrection::query()->sole();
        $this->assertSame('pending', $correction->status);
        $this->assertSame(2, $game->rosterEntries()->count());
        $this->get($url)->assertOk()->assertSee('Фактическая замена')->assertSee('Ожидает подтверждения');
        $decisionUrl = route('events.games.historical-corrections.decide', [...$params, $correction->id]);
        $this->actingAs($player)->get($url)->assertForbidden();
        $this->post($decisionUrl, ['decision' => 'approve'])->assertForbidden();
        $other = Event::factory()->create(['organizer_actor_id' => $actor->id]);
        $this->actingAs($owner)->get(route('events.games.historical-corrections.index', [
            $other->routeIdentifier(), $game->id,
        ]))->assertNotFound();
        $this->post($decisionUrl, ['decision' => 'approve'])->assertRedirect($url);
        $this->assertSame('applied', $correction->fresh()->status);
        $this->assertSame(3, $game->rosterEntries()->count());
        $this->assertSame(2, $game->playerStatistics()->count());
    }

    public function test_outsider_cannot_propose_and_feature_gate_is_closed(): void
    {
        [$game, $actor, $source, $player, $service] = $this->fixture();
        $outsider = app(CurrentActorResolver::class)->resolve($player, null);
        try {
            $service->propose($game, $outsider, $source, 'A', 'Unauthorized');
            $this->fail('Must reject outsider');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        config()->set('features.invitations.historical_game_corrections', false);
        try {
            $service->propose($game, $actor, $source, 'A', 'Disabled');
            $this->fail('Must reject disabled feature');
        } catch (HttpException $exception) {
            $this->assertSame(404, $exception->getStatusCode());
        }
        $this->assertDatabaseCount('game_historical_corrections', 0);
    }
}
