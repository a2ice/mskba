<?php

namespace Tests\Feature\Telegram;

use App\Modules\Event\Domain\Enums\EventParticipantStatusEnum;
use App\Modules\Event\Domain\Enums\EventTypeEnum;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Telegram\Application\Services\TelegramEventPollTerms;
use App\Modules\Telegram\Application\UseCases\ApplyInitialTelegramPollParticipation;
use App\Modules\Telegram\Application\UseCases\RecordTelegramPollAnswer;
use App\Modules\Telegram\Domain\Enums\TelegramEventPublicationMode;
use App\Modules\Telegram\Domain\Models\TelegramAccount;
use App\Modules\Telegram\Domain\Models\TelegramEventPoll;
use App\Modules\Telegram\Domain\Models\TelegramEventPublication;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use InvalidArgumentException;
use Tests\TestCase;

final class ApplyInitialTelegramPollParticipationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Http::fake();
        config([
            'telegram.bot_token' => '123456:rsvp-test',
            'telegram.updates_transport' => 'webhook',
        ]);
    }

    public function test_initial_rsvp_uses_canonical_user_and_cannot_apply_twice(): void
    {
        $event = $this->event();
        $user = $this->user();
        $poll = $this->poll($event, 'first');
        $this->vote($poll, 100, [0]);

        $this->assertSame('applied', $this->apply($event, $user));
        $this->assertDatabaseHas('event_participants', [
            'event_id' => $event->id, 'user_id' => $user->id, 'status' => 'confirmed',
        ]);
        $this->assertSame('unchanged', $this->apply($event, $user));
        $this->assertSame(1, $event->participants()->where('user_id', $user->id)->count());
        $this->assertSame(1, DB::table('social_action_logs')->where('user_id', $user->id)
            ->where('scope_id', $event->id)->where('action_type', 'rsvp')->count());
        Http::assertNothingSent();
    }

    public function test_existing_portal_response_survives_revote_and_retraction(): void
    {
        $event = $this->event();
        $user = $this->user();
        $poll = $this->poll($event, 'first');
        app(\App\Modules\Event\Application\UseCases\SetEventParticipationHandler::class)
            ->handle($event->routeIdentifier(), $user, EventParticipantStatusEnum::CONFIRMED);
        $this->vote($poll, 100, [1]);
        $this->assertSame('existing_response', $this->apply($event, $user));
        $this->vote($poll, 101, []);
        $this->assertSame('existing_response', $this->apply($event, $user));
        $this->assertDatabaseHas('event_participants', [
            'event_id' => $event->id, 'user_id' => $user->id, 'status' => 'confirmed',
        ]);
    }

    public function test_conflict_and_retracted_vote_do_not_create_participant(): void
    {
        $event = $this->event();
        $user = $this->user();
        $first = $this->poll($event, 'first');
        $second = $this->poll($event, 'second', '-100456');
        $this->vote($first, 100, [0]);
        $this->vote($second, 101, [1]);
        $this->assertSame('conflict', $this->apply($event, $user));
        $this->vote($first, 102, []);
        $this->vote($second, 103, []);
        $this->assertSame('no_intention', $this->apply($event, $user));
        $this->assertFalse($event->participants()->where('user_id', $user->id)->exists());
    }

    public function test_unverified_contact_and_paid_event_do_not_create_participant(): void
    {
        $event = $this->event();
        $user = $this->user(false);
        $poll = $this->poll($event, 'first');
        $this->vote($poll, 100, [0]);
        $this->assertSame('identity_not_ready', $this->apply($event, $user));

        $user->contacts()->create([
            'type' => 'email', 'value' => 'poll-verified@example.test', 'verified_at' => now(),
        ]);
        $event->update(['is_paid' => true]);
        $this->assertSame('event_requires_portal', $this->apply($event, $user));
        $this->assertFalse($event->participants()->where('user_id', $user->id)->exists());
    }

    public function test_capacity_is_enforced_by_existing_rsvp_writer(): void
    {
        $event = $this->event(['max_participants' => 1]);
        $user = $this->user();
        $other = User::factory()->withVerifiedContact()->create();
        app(\App\Modules\Event\Application\UseCases\SetEventParticipationHandler::class)
            ->handle($event->routeIdentifier(), $other, EventParticipantStatusEnum::CONFIRMED);
        $poll = $this->poll($event, 'first');
        $this->vote($poll, 100, [0]);

        try {
            $this->apply($event, $user);
            $this->fail('A full event must reject the poll RSVP.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('заняты', $exception->getMessage());
        }

        $this->assertFalse($event->participants()->where('user_id', $user->id)->exists());
    }

    public function test_tentative_and_declined_options_use_existing_statuses(): void
    {
        $user = $this->user();
        foreach ([2 => 'tentative', 1 => 'left'] as $option => $status) {
            $event = $this->event();
            $poll = $this->poll($event, 'poll-'.$option);
            $this->vote($poll, 100 + $option, [$option]);
            $this->assertSame('applied', $this->apply($event, $user));
            $this->assertDatabaseHas('event_participants', [
                'event_id' => $event->id, 'user_id' => $user->id, 'status' => $status,
            ]);
        }
    }

    public function test_poll_owned_rsvp_can_revote_then_explicitly_retract(): void
    {
        $event = $this->event();
        $user = $this->user();
        $poll = $this->poll($event, 'first');
        $this->vote($poll, 100, [0]);
        $this->assertSame('applied', $this->apply($event, $user));
        $this->vote($poll, 101, [2]);
        $this->assertSame('applied', $this->apply($event, $user));
        $this->vote($poll, 102, []);
        $this->assertSame('applied', $this->apply($event, $user));
        $this->assertDatabaseHas('event_participants', [
            'event_id' => $event->id, 'user_id' => $user->id, 'status' => 'left',
        ]);
        $this->assertDatabaseCount('event_participant_rsvp_sources', 1);
    }

    public function test_same_status_portal_reaffirmation_revokes_poll_ownership(): void
    {
        $event = $this->event();
        $user = $this->user();
        $poll = $this->poll($event, 'first');
        $this->vote($poll, 100, [0]);
        $this->assertSame('applied', $this->apply($event, $user));
        app(\App\Modules\Event\Application\UseCases\SetEventParticipationHandler::class)
            ->handle($event->routeIdentifier(), $user, EventParticipantStatusEnum::CONFIRMED);
        $this->assertDatabaseCount('event_participant_rsvp_sources', 0);
        $this->vote($poll, 101, []);
        $this->assertSame('existing_response', $this->apply($event, $user));
        $this->assertDatabaseHas('event_participants', [
            'event_id' => $event->id, 'user_id' => $user->id, 'status' => 'confirmed',
        ]);
    }

    public function test_bulk_participant_write_revokes_poll_ownership(): void
    {
        $event = $this->event();
        $user = $this->user();
        $poll = $this->poll($event, 'first');
        $this->vote($poll, 100, [0]);
        $this->assertSame('applied', $this->apply($event, $user));

        DB::table('event_participants')->where('event_id', $event->id)
            ->where('user_id', $user->id)->update(['status' => 'tentative']);
        $this->assertDatabaseCount('event_participant_rsvp_sources', 0);
        $this->vote($poll, 101, [1]);
        $this->assertSame('existing_response', $this->apply($event, $user));
    }

    public function test_closure_is_not_retraction_and_changed_conditions_block_old_poll(): void
    {
        $event = $this->event();
        $user = $this->user();
        $poll = $this->poll($event, 'first');
        $this->vote($poll, 100, [0]);
        $this->assertSame('applied', $this->apply($event, $user));
        $poll->update(['status' => 'closed', 'closed_at' => now()]);
        $this->assertSame('no_intention', $this->apply($event, $user));
        $poll->update(['status' => 'open', 'closed_at' => null]);
        $event->update(['time_comment' => 'Условия изменены']);
        $this->vote($poll, 101, [1]);
        $this->assertSame('existing_response', $this->apply($event, $user));
        $this->assertDatabaseHas('event_participants', [
            'event_id' => $event->id, 'user_id' => $user->id, 'status' => 'confirmed',
        ]);
    }

    public function test_old_poll_cannot_create_initial_rsvp_after_conditions_change(): void
    {
        $event = $this->event();
        $user = $this->user();
        $poll = $this->poll($event, 'first');
        $event->update(['time_comment' => 'Другие условия']);
        $this->vote($poll, 100, [0]);
        $this->assertSame('no_intention', $this->apply($event, $user));
        $this->assertFalse($event->participants()->where('user_id', $user->id)->exists());
    }

    public function test_closed_event_is_ineligible_even_if_its_schedule_is_future(): void
    {
        $event = $this->event();
        $user = $this->user();
        $poll = $this->poll($event, 'closed-event');
        $this->vote($poll, 100, [0]);
        $this->assertSame('applied', $this->apply($event, $user));
        $event->forceFill(['closed_at' => now(), 'closed_by_actor_id' => $event->organizer_actor_id])->save();
        $this->assertFalse(app(ApplyInitialTelegramPollParticipation::class)->eligible($event->fresh()));
        $this->vote($poll, 101, [1]);
        $this->assertSame('event_requires_portal', $this->apply($event, $user));
        $this->assertDatabaseHas('event_participants', [
            'event_id' => $event->id, 'user_id' => $user->id, 'status' => 'confirmed',
        ]);
    }

    public function test_pending_external_rental_prevents_poll_rsvp_without_booking(): void
    {
        $event = $this->event();
        $user = $this->user();
        $poll = $this->poll($event, 'pending-rental');
        $this->assertTrue(app(ApplyInitialTelegramPollParticipation::class)->eligible($event));
        $court = $event->venue->primaryCourt()->firstOrFail();
        $uuid = (string) \Illuminate\Support\Str::uuid();
        \App\Modules\VenueBooking\Domain\Models\VenueExternalRentalClaim::query()->create([
            'public_id' => $uuid, 'venue_id' => $event->venue_id, 'venue_court_id' => $court->id,
            'requester_user_id' => $user->id, 'created_by_actor_id' => $event->organizer_actor_id,
            'idempotency_key' => $uuid, 'payload_hash' => hash('sha256', $uuid), 'scope' => 'whole',
            'starts_at' => $event->starts_at, 'ends_at' => $event->ends_at,
            'planned_event_id' => $event->id, 'status' => 'pending',
        ]);
        $this->assertNull($event->fresh()->booking_id);
        $this->assertFalse(app(ApplyInitialTelegramPollParticipation::class)->eligible($event->fresh()));
        $this->vote($poll, 100, [0]);
        $this->assertSame('event_requires_portal', $this->apply($event, $user));
        $this->assertFalse($event->participants()->where('user_id', $user->id)->exists());
        $this->assertDatabaseCount('venue_bookings', 0);
        $this->assertDatabaseCount('venue_booking_payment_attempts', 0);
    }

    private function event(array $attributes = []): Event
    {
        return Event::factory()->create([
            'type' => EventTypeEnum::TRAINING,
            'time_confirmed' => true, 'is_paid' => false,
            'max_participants' => 10,
            ...$attributes,
        ]);
    }

    private function user(bool $verified = true): User
    {
        $factory = User::factory();
        $user = ($verified ? $factory->withVerifiedContact() : $factory)->create();
        TelegramAccount::query()->create(['user_id' => $user->id, 'telegram_user_id' => 777]);

        return $user;
    }

    private function poll(Event $event, string $pollId, string $chatId = '-100123'): TelegramEventPoll
    {
        // Telegram message IDs are unique per chat even across events.
        $messageId = 500 + $event->id * 2;
        $publication = TelegramEventPublication::query()->create([
            'event_id' => $event->id, 'chat_id' => $chatId, 'message_id' => $messageId,
            'mode' => TelegramEventPublicationMode::CARD_WITH_POLL, 'status' => 'published',
        ]);

        return $publication->polls()->create([
            'generation' => 1, 'bot_id' => '123456', 'poll_id' => $pollId,
            'message_id' => $messageId + 1, 'status' => 'open', 'published_at' => now(),
            'terms_hash' => TelegramEventPollTerms::hash($event->fresh()),
        ]);
    }

    private function vote(TelegramEventPoll $poll, int $updateId, array $options): void
    {
        app(RecordTelegramPollAnswer::class)->handle([
            'poll_id' => $poll->poll_id, 'user' => ['id' => 777, 'is_bot' => false],
            'option_ids' => $options,
        ], $updateId);
    }

    private function apply(Event $event, User $user): string
    {
        return app(ApplyInitialTelegramPollParticipation::class)->handle($event->id, $user->id);
    }
}
