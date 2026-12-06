<?php

namespace Tests\Feature\Invitation;

use App\Modules\Event\Domain\Enums\EventStatusEnum;
use App\Modules\Event\Domain\Enums\EventTypeEnum;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Identity\Application\Services\CurrentActorResolver;
use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Invitation\Application\Services\EventAttendanceInvitationService;
use App\Modules\Notification\Application\Services\DirectMessageBlockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class EventAttendanceInvitationServiceTest extends TestCase
{
    use RefreshDatabase;

    private function user(): User
    {
        return User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
    }

    private function fixture(): array
    {
        $owner = $this->user();
        $actor = app(CurrentActorResolver::class)->resolve($owner, null);
        $event = Event::factory()->create([
            'organizer_actor_id' => $actor->id,
            'type' => EventTypeEnum::TRAINING,
            'status' => EventStatusEnum::COMPLETED,
            'starts_at' => now()->subHours(3), 'ends_at' => now()->subHour(),
            'max_participants' => 1,
            'is_paid' => true, 'total_cost_minor' => 100000, 'participant_cost_minor' => 100000,
        ]);

        return [$owner, $event, app(EventAttendanceInvitationService::class)];
    }

    public function test_individual_links_add_actual_players_beyond_planned_capacity(): void
    {
        [$owner, $event, $service] = $this->fixture();
        $first = $this->user();
        $second = $this->user();
        [$a, $tokenA] = $service->issue($event, $owner);
        [$b, $tokenB] = $service->issue($event, $owner);
        $this->assertNotSame($tokenA, $tokenB);
        $this->assertSame($a->id, $service->findByToken($tokenA)->id);
        $this->assertSame('completed', $service->accept($a, $first)->status);
        $this->assertSame('completed', $service->accept($b, $second)->status);
        $service->accept($a, $first);
        $this->assertSame(2, $event->participants()->where('status', 'confirmed')->whereIn('user_id', [$first->id, $second->id])->count());
        $this->assertSame(1, $a->events()->where('event', 'attendance_recorded')->count());
        $this->assertSame(1, $event->fresh()->max_participants);
        $this->assertSame(EventStatusEnum::COMPLETED, $event->fresh()->status);
        $this->assertSame(100000, $event->fresh()->participant_cost_minor);
        $this->assertSame(100000, $event->fresh()->total_cost_minor);
        $this->assertNull($event->fresh()->booking_id);
        $this->assertSame(0, $event->games()->count());

        $third = $this->user();
        $this->assertHttp(403, fn () => $service->accept($a, $third));
        $this->assertDatabaseMissing('event_participants', ['event_id' => $event->id, 'user_id' => $third->id]);
    }

    public function test_issuer_authority_expiry_revocation_and_block_are_checked(): void
    {
        [$owner, $event, $service] = $this->fixture();
        $recipient = $this->user();
        $this->assertHttp(403, fn () => $service->issue($event, $recipient));
        [$a] = $service->issue($event, $owner);
        $service->revoke($a, $owner);
        $this->assertHttp(410, fn () => $service->accept($a, $recipient));

        [$b] = $service->issue($event, $owner, days: 1);
        $this->travel(2)->days();
        $this->assertHttp(410, fn () => $service->accept($b, $recipient));

        [$c] = $service->issue($event, $owner);
        app(DirectMessageBlockService::class)->update($recipient, $owner, true);
        $this->assertHttp(403, fn () => $service->accept($c, $recipient));
        $this->assertNull($c->fresh()->accepted_user_id);
        $this->assertDatabaseMissing('event_participants', ['event_id' => $event->id, 'user_id' => $recipient->id]);
    }

    public function test_future_and_cancelled_events_do_not_issue_attendance_links(): void
    {
        [$owner, $event, $service] = $this->fixture();
        $event->update(['status' => EventStatusEnum::PUBLISHED, 'starts_at' => now()->addDay(), 'ends_at' => now()->addDays(2)]);
        $this->assertHttp(409, fn () => $service->issue($event, $owner));
        $event->update(['status' => EventStatusEnum::CANCELLED]);
        $this->assertHttp(409, fn () => $service->issue($event, $owner));
    }

    public function test_non_primary_tournament_game_excludes_event_from_historical_attendance(): void
    {
        [$owner, $event, $service] = $this->fixture();
        $recipient = $this->user();
        [$offer] = $service->issue($event, $owner);
        $game = \App\Modules\Event\Domain\Models\Game::query()->create([
            'event_id' => $event->id, 'created_by_actor_id' => $event->organizer_actor_id,
            'status' => \App\Modules\Event\Domain\Enums\GameStatusEnum::COMPLETED,
        ]);
        $tournament = \App\Modules\Tournament\Domain\Models\Tournament::factory()->create();
        $entries = collect(['A', 'B'])->map(fn ($name) => $tournament->entries()->create([
            'name' => $name, 'source' => \App\Modules\Tournament\Domain\Enums\TournamentEntrySourceEnum::ASSEMBLED,
            'status' => \App\Modules\Tournament\Domain\Enums\TournamentEntryStatusEnum::ACTIVE,
        ]));
        $match = \App\Modules\Tournament\Domain\Models\TournamentMatch::query()->create([
            'tournament_id' => $tournament->id, 'entry_a_id' => $entries[0]->id,
            'entry_b_id' => $entries[1]->id, 'game_id' => $game->id, 'round' => 1, 'sequence' => 1,
        ]);
        $this->assertNull($event->fresh()->primary_game_id);
        $this->assertHttp(409, fn () => $service->issue($event->fresh(), $owner));
        $this->assertHttp(409, fn () => $service->accept($offer, $recipient));
        $match->delete();
        $this->assertHttp(409, fn () => $service->issue($event->fresh(), $owner));
        $this->assertNull($offer->fresh()->accepted_user_id);
    }

    private function assertHttp(int $status, callable $operation): void
    {
        try {
            $operation();
            $this->fail('Expected operation to be denied.');
        } catch (HttpException $exception) {
            $this->assertSame($status, $exception->getStatusCode());
        }
    }
}
