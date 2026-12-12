<?php

namespace Tests\Feature\Telegram;

use App\Modules\Event\Domain\Enums\EventStatusEnum;
use App\Modules\Event\Domain\Enums\EventTypeEnum;
use App\Modules\Event\Domain\Enums\EventVisibilityEnum;
use App\Modules\Event\Domain\Enums\GameFormatEnum;
use App\Modules\Event\Domain\Enums\GameRecruitmentModeEnum;
use App\Modules\Event\Domain\Enums\GameScoringTypeEnum;
use App\Modules\Event\Domain\Enums\GameStatusEnum;
use App\Modules\Event\Domain\Enums\GameTimingModeEnum;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Event\Domain\Models\Game;
use App\Modules\Telegram\Application\Services\TelegramPollParticipationPolicy;
use App\Modules\Telegram\Application\Services\TelegramPollRsvpEligibility;
use App\Modules\Telegram\Domain\Enums\TelegramPollParticipationPath as Path;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

final class TelegramPollParticipationPolicyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Http::fake();
    }

    public function test_free_training_and_game_without_standalone_admission_use_event_rsvp(): void
    {
        foreach ([EventTypeEnum::TRAINING, EventTypeEnum::GAME, EventTypeEnum::GAME_TRAINING] as $type) {
            $event = $this->event(['type' => $type]);
            $this->assertSame(Path::EVENT_RSVP, $this->path($event));
            $this->assertTrue(app(TelegramPollRsvpEligibility::class)->eligible($event->fresh()));
        }
    }

    public function test_paid_and_unknown_price_require_portal_cost_confirmation(): void
    {
        foreach ([['is_paid' => true], ['is_paid' => true, 'participant_cost_minor' => 150000],
            ['total_cost_minor' => 150000]] as $attributes) {
            $this->assertSame(Path::COST_CONFIRMATION, $this->path($this->event($attributes)));
        }

        $event = $this->event(['is_paid' => true]);
        $this->game($event, GameRecruitmentModeEnum::INDIVIDUAL_DRAFT);
        $this->assertSame(Path::COST_CONFIRMATION, $this->path($event));
    }

    public function test_standalone_individual_application_is_distinct_from_confirmed_participation(): void
    {
        $event = $this->event();
        $game = $this->game($event, GameRecruitmentModeEnum::INDIVIDUAL_DRAFT);
        $before = DB::table('event_participants')->count();
        $this->assertSame(Path::INDIVIDUAL_APPLICATION, $this->path($event));
        $this->assertFalse(app(TelegramPollRsvpEligibility::class)->eligible($event->fresh()));
        $this->assertSame(0, $game->admissions()->count());
        $this->assertSame($before, DB::table('event_participants')->count());
        $game->update(['accepts_applications' => false]);
        $this->assertSame(Path::PORTAL_ONLY, $this->path($event));
        Http::assertNothingSent();
    }

    public function test_preformed_teams_never_use_individual_rsvp_even_for_paid_game(): void
    {
        $event = $this->event(['is_paid' => true]);
        $this->game($event, GameRecruitmentModeEnum::PREFORMED_TEAMS);
        $this->assertSame(Path::TEAM_PORTAL, $this->path($event));
        $event->update(['is_paid' => false]);
        $this->assertFalse(app(TelegramPollRsvpEligibility::class)->eligible($event->fresh()));
    }

    public function test_event_first_games_do_not_change_event_wide_routing(): void
    {
        $event = $this->event();
        $game = $this->game($event, GameRecruitmentModeEnum::PREFORMED_TEAMS, true);
        $this->assertSame(Path::EVENT_RSVP, $this->path($event));
        $this->assertTrue(app(TelegramPollRsvpEligibility::class)->eligible($event->fresh()));
        $this->assertSame(0, $game->admissions()->count());
    }

    public function test_private_cancelled_past_and_unconfirmed_events_are_not_automatic(): void
    {
        $this->assertSame(Path::UNAVAILABLE, $this->path($this->event(['visibility' => EventVisibilityEnum::PRIVATE])));
        $this->assertSame(Path::UNAVAILABLE, $this->path($this->event(['status' => EventStatusEnum::CANCELLED])));
        $this->assertSame(Path::UNAVAILABLE, $this->path($this->event([
            'starts_at' => now()->subHour(), 'ends_at' => now()->addHour(),
        ])));
        $this->assertSame(Path::PORTAL_ONLY, $this->path($this->event(['time_confirmed' => false])));
    }

    private function path(Event $event): Path
    {
        return app(TelegramPollParticipationPolicy::class)->forEvent($event->fresh());
    }

    private function event(array $attributes = []): Event
    {
        return Event::factory()->create([
            'type' => EventTypeEnum::GAME,
            'time_confirmed' => true, 'is_paid' => false,
            'total_cost_minor' => 0, 'participant_cost_minor' => 0,
            ...$attributes,
        ]);
    }

    private function game(Event $event, GameRecruitmentModeEnum $mode, bool $eventPlanning = false): Game
    {
        $game = Game::query()->create([
            'event_id' => $event->id,
            'created_by_actor_id' => $event->organizer_actor_id,
            'status' => GameStatusEnum::SCHEDULED,
            'recruitment_mode' => $mode,
            'uses_event_planning' => $eventPlanning,
            'accepts_applications' => true,
            'format' => GameFormatEnum::STREETBALL_3X3,
            'timing_mode' => GameTimingModeEnum::WHOLE_GAME,
            'side_a_size' => 3,
            'side_b_size' => 3,
            'scoring_type' => GameScoringTypeEnum::STREETBALL,
        ]);
        $event->forceFill(['primary_game_id' => $game->id])->save();

        return $game->refresh();
    }
}
