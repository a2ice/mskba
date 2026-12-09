<?php

namespace Tests\Feature\Telegram;

use App\Modules\Event\Domain\Enums\EventParticipantRoleEnum;
use App\Modules\Event\Domain\Enums\EventParticipantStatusEnum;
use App\Modules\Event\Domain\Enums\EventResponsibilityStatusEnum;
use App\Modules\Event\Domain\Enums\EventTypeEnum;
use App\Modules\Event\Domain\Enums\GameStatusEnum;
use App\Modules\Event\Domain\Events\EventChanged;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Event\Domain\Models\Game;
use App\Modules\Identity\Domain\Enums\UserRegistrationChannelEnum;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Telegram\Application\UseCases\HandleEventParticipationCallback;
use App\Modules\Telegram\Application\UseCases\PrepareTelegramEventPublicationsHandler;
use App\Modules\Telegram\Domain\Models\TelegramAccount;
use App\Modules\Telegram\Domain\Models\TelegramChat;
use App\Modules\Telegram\Domain\Models\TelegramEventPublication;
use App\Modules\Telegram\Infrastructure\Jobs\ProcessTelegramCallbackJob;
use App\Modules\Telegram\Infrastructure\Jobs\ProcessTelegramMessageJob;
use App\Modules\Telegram\Infrastructure\Jobs\SyncTelegramEventPublicationJob;
use App\Modules\Venue\Domain\Models\VenueCourt;
use App\Modules\VenueBooking\Domain\Models\VenueBookingPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

final class TelegramEventIntegrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'telegram.bot_token' => '123456:test-token',
            'telegram.bot_username' => 'MSKBABot',
            'telegram.main_chat_id' => '-1002136558099',
            'telegram.webhook_secret' => 'webhook-test-secret',
            'telegram.api_ip' => null,
            'telegram.http_proxy' => null,
            'telegram.updates_transport' => 'webhook',
        ]);

        Cache::forget('telegram:updates:offset');
    }

    public function test_public_event_is_published_to_main_chat_with_mini_app_link_only(): void
    {
        $event = Event::factory()->create([
            'title' => 'Игра у метро',
            'type' => EventTypeEnum::GAME_TRAINING,
            'description' => null,
            'max_participants' => 10,
        ]);
        $organizer = User::factory()->create();
        $event->participants()->create([
            'user_id' => $organizer->id,
            'role' => EventParticipantRoleEnum::ORGANIZER,
            'status' => EventParticipantStatusEnum::CONFIRMED,
            'joined_at' => now(),
        ]);
        $responsible = User::factory()->create(['username' => 'game-responsible']);
        $event->participants()->create([
            'user_id' => $responsible->id,
            'role' => EventParticipantRoleEnum::PARTICIPANT,
            'status' => EventParticipantStatusEnum::CONFIRMED,
            'joined_at' => now(),
            'confirmation_version' => (int) ($event->participation_confirmation_version ?? 1),
            'responsibility_status' => EventResponsibilityStatusEnum::ACCEPTED,
        ]);
        $game = Game::query()->create([
            'event_id' => $event->id,
            'created_by_actor_id' => $event->organizer_actor_id,
            'title' => 'Игра до семи',
            'status' => GameStatusEnum::SCHEDULED->value,
            'side_a_size' => 2,
            'side_b_size' => 2,
        ]);
        $game->sides()->createMany([
            ['slot' => 'A', 'display_name' => 'Оранжевые', 'score' => 7],
            ['slot' => 'B', 'display_name' => 'Чёрные', 'score' => 5],
        ]);
        $publication = TelegramEventPublication::query()->create([
            'event_id' => $event->id,
            'chat_id' => '-1002136558099',
            'status' => 'pending',
        ]);

        Http::fake([
            'https://api.telegram.org/bot123456:test-token/sendMessage' => Http::response([
                'ok' => true,
                'result' => ['message_id' => 501],
            ]),
        ]);

        app()->call([new SyncTelegramEventPublicationJob($event->id, 'change', $publication->id), 'handle']);

        $this->assertDatabaseHas('telegram_event_publications', [
            'event_id' => $event->id,
            'chat_id' => '-1002136558099',
            'message_id' => 501,
            'status' => 'published',
        ]);

        // Assert the recorded request field by field. The previous compound
        // predicate reported only "An expected request was not recorded" and
        // concealed the actual mismatch, despite a published DB row.
        $sent = Http::recorded()->first(
            fn (array $record) => $record[0]->url()
                === 'https://api.telegram.org/bot123456:test-token/sendMessage',
        );
        $this->assertNotNull($sent, 'Expected one Telegram sendMessage request.');
        $request = $sent[0];
        $text = (string) $request['text'];
        $buttons = $request['reply_markup']['inline_keyboard'];

        $this->assertSame('-1002136558099', (string) $request['chat_id']);
        // Telegram renders escaped HTML. Faker-generated venue names may contain apostrophes.
        $this->assertStringContainsString('<b>Играем на '.e($event->venue->name).'</b>', $text);
        $this->assertStringContainsString('Тип активности: Игровая тренировка', $text);
        $this->assertStringContainsString('Описание: —', $text);
        $this->assertStringContainsString('Площадка: '.e($event->venue->name), $text);
        $this->assertStringContainsString('Пойду: 2/10', $text);
        $this->assertStringContainsString('Подумаю: 0', $text);
        $this->assertStringContainsString('Ответственные: game-responsible', $text);
        $this->assertStringContainsString('Игра до семи', $text);
        $this->assertStringContainsString('Оранжевые <b>—:—</b> Чёрные', $text);
        $this->assertCount(1, $buttons);
        $this->assertSame('Подробнее', $buttons[0][0]['text']);
        $this->assertArrayNotHasKey('callback_data', $buttons[0][0]);
        $this->assertSame("https://t.me/MSKBABot?startapp=event_{$event->id}", $buttons[0][0]['url']);
    }

    public function test_unchanged_publication_skips_edit_but_changed_card_is_synced(): void
    {
        Queue::fake();
        $event = Event::factory()->create(['description' => 'Original']);
        $publication = TelegramEventPublication::query()->create([
            'event_id' => $event->id, 'chat_id' => '-1002136558099', 'status' => 'pending',
        ]);
        Http::fake([
            '*/sendMessage' => Http::response(['ok' => true, 'result' => ['message_id' => 501]]),
            '*/editMessageText' => Http::response(['ok' => true, 'result' => true]),
        ]);

        app()->call([new SyncTelegramEventPublicationJob($event->id, 'change', $publication->id), 'handle']);
        $hash = $publication->fresh()->content_hash;
        $this->assertNotNull($hash);
        app()->call([new SyncTelegramEventPublicationJob($event->id, 'change', $publication->id), 'handle']);
        Http::assertSentCount(1);

        $event->forceFill(['description' => 'Changed'])->save();
        app()->call([new SyncTelegramEventPublicationJob($event->id, 'change', $publication->id), 'handle']);
        Http::assertSentCount(2);
        $this->assertNotSame($hash, $publication->fresh()->content_hash);
    }

    public function test_unknown_send_outcome_is_not_automatically_republished(): void
    {
        Queue::fake();
        $event = Event::factory()->create();
        $publication = TelegramEventPublication::query()->create([
            'event_id' => $event->id, 'chat_id' => '-1002136558099', 'status' => 'pending',
        ]);
        Http::fake(['*/sendMessage' => Http::response(['ok' => false], 502)]);

        try {
            app()->call([new SyncTelegramEventPublicationJob($event->id, 'change', $publication->id), 'handle']);
            $this->fail('Expected uncertain delivery failure.');
        } catch (\App\Modules\Telegram\Infrastructure\Exceptions\TelegramBotApiException) {
            $this->assertNotNull($publication->fresh()->send_started_at);
        }

        app()->call([new SyncTelegramEventPublicationJob($event->id, 'change', $publication->id), 'handle']);
        Http::assertSentCount(1);
        $this->assertSame('failed', $publication->fresh()->status);
        $this->assertNull($publication->fresh()->message_id);
    }

    public function test_explicit_telegram_rejection_can_be_retried(): void
    {
        Queue::fake();
        $event = Event::factory()->create();
        $publication = TelegramEventPublication::query()->create([
            'event_id' => $event->id, 'chat_id' => '-1002136558099', 'status' => 'pending',
        ]);
        Http::fake(['*/sendMessage' => Http::sequence()
            ->push(['ok' => false, 'error_code' => 400, 'description' => 'Bad Request'], 400)
            ->push(['ok' => true, 'result' => ['message_id' => 501]])]);

        try {
            app()->call([new SyncTelegramEventPublicationJob($event->id, 'change', $publication->id), 'handle']);
            $this->fail('Expected explicit rejection.');
        } catch (\App\Modules\Telegram\Infrastructure\Exceptions\TelegramBotApiException) {
            $this->assertNull($publication->fresh()->send_started_at);
        }

        app()->call([new SyncTelegramEventPublicationJob($event->id, 'change', $publication->id), 'handle']);
        Http::assertSentCount(2);
        $this->assertSame(501, $publication->fresh()->message_id);
    }

    public function test_rate_limit_releases_job_and_blocks_other_chats_without_sending(): void
    {
        Queue::fake();
        $event = Event::factory()->create();
        $first = TelegramEventPublication::query()->create([
            'event_id' => $event->id, 'chat_id' => '-1001111111111', 'status' => 'pending',
        ]);
        $second = TelegramEventPublication::query()->create([
            'event_id' => $event->id, 'chat_id' => '-1002222222222', 'status' => 'pending',
        ]);
        Http::fake(['*/sendMessage' => Http::sequence()
            ->push(['ok' => false, 'error_code' => 429, 'description' => 'Too Many Requests',
                'parameters' => ['retry_after' => 90]], 429)
            ->push(['ok' => true, 'result' => ['message_id' => 602]])]);

        $job = (new SyncTelegramEventPublicationJob($event->id, 'change', $first->id))->withFakeQueueInteractions();
        app()->call([$job, 'handle']);
        $job->assertReleased(90);
        $this->assertNull($first->fresh()->send_started_at);

        $other = (new SyncTelegramEventPublicationJob($event->id, 'change', $second->id))->withFakeQueueInteractions();
        app()->call([$other, 'handle']);
        $other->assertReleased();
        Http::assertSentCount(1);
        $this->assertNull($second->fresh()->send_started_at);
        $this->assertSame('pending', $second->fresh()->status);

        $this->travel(91)->seconds();
        app()->call([new SyncTelegramEventPublicationJob($event->id, 'change', $second->id), 'handle']);
        $this->assertSame(602, $second->fresh()->message_id);
        Http::assertSentCount(2);
    }

    public function test_existing_message_not_modified_response_backfills_hash(): void
    {
        Queue::fake();
        $event = Event::factory()->create();
        $publication = TelegramEventPublication::query()->create([
            'event_id' => $event->id, 'chat_id' => '-1002136558099',
            'status' => 'published', 'message_id' => 501,
        ]);
        Http::fake(['*/editMessageText' => Http::response([
            'ok' => false, 'error_code' => 400,
            'description' => 'Bad Request: message is not modified',
        ], 400)]);

        app()->call([new SyncTelegramEventPublicationJob($event->id, 'change', $publication->id), 'handle']);
        $this->assertNotNull($publication->fresh()->content_hash);
        app()->call([new SyncTelegramEventPublicationJob($event->id, 'change', $publication->id), 'handle']);
        Http::assertSentCount(1);
    }

    public function test_aggregate_sync_fans_out_one_job_per_publication_without_network_calls(): void
    {
        Queue::fake();
        Http::fake();
        $event = Event::factory()->create();
        $first = TelegramEventPublication::query()->create([
            'event_id' => $event->id, 'chat_id' => '-1001111111111', 'status' => 'pending',
        ]);
        $second = TelegramEventPublication::query()->create([
            'event_id' => $event->id, 'chat_id' => '-1002222222222', 'status' => 'pending',
        ]);
        Queue::fake();

        app()->call([new SyncTelegramEventPublicationJob($event->id), 'handle']);

        Http::assertNothingSent();
        Queue::assertPushed(SyncTelegramEventPublicationJob::class, 2);
        foreach ([$first, $second] as $publication) {
            Queue::assertPushedOn('telegram-background', SyncTelegramEventPublicationJob::class,
                fn (SyncTelegramEventPublicationJob $job): bool => $job->eventId === $event->id
                    && $job->publicationId === $publication->id);
        }
    }

    public function test_change_fanout_delays_child_but_scheduled_refresh_does_not(): void
    {
        Queue::fake();
        Http::fake();
        config(['telegram.event_publication.coalesce_seconds' => 3]);
        $event = Event::factory()->create();
        $publication = TelegramEventPublication::query()->create([
            'event_id' => $event->id, 'chat_id' => '-1001111111111', 'status' => 'pending',
        ]);
        Queue::fake();

        app()->call([new SyncTelegramEventPublicationJob($event->id), 'handle']);

        Queue::assertPushed(SyncTelegramEventPublicationJob::class,
            fn (SyncTelegramEventPublicationJob $job): bool => $job->publicationId === $publication->id
                && $job->delay === 3);
        Http::assertNothingSent();

        Queue::fake();
        app()->call([new SyncTelegramEventPublicationJob($event->id, 'start:1900000000'), 'handle']);

        Queue::assertPushed(SyncTelegramEventPublicationJob::class,
            fn (SyncTelegramEventPublicationJob $job): bool => $job->publicationId === $publication->id
                && $job->delay === null);
    }

    public function test_delayed_child_reads_latest_state_instead_of_dispatch_time_snapshot(): void
    {
        Queue::fake();
        config(['telegram.event_publication.coalesce_seconds' => 3]);
        $event = Event::factory()->create(['description' => 'Before votes']);
        $publication = TelegramEventPublication::query()->create([
            'event_id' => $event->id, 'chat_id' => '-1001111111111', 'status' => 'pending',
        ]);
        Queue::fake();
        Http::fake(['*/sendMessage' => Http::response(['ok' => true, 'result' => ['message_id' => 501]])]);

        app()->call([new SyncTelegramEventPublicationJob($event->id), 'handle']);
        $child = Queue::pushed(SyncTelegramEventPublicationJob::class,
            fn (SyncTelegramEventPublicationJob $job): bool => $job->publicationId === $publication->id)->sole();
        $event->forceFill(['description' => 'Intermediate'])->save();
        $event->forceFill(['description' => 'Final state'])->save();

        app()->call([$child, 'handle']);

        Http::assertSentCount(1);
        Http::assertSent(fn ($request): bool => str_contains((string) $request['text'], 'Final state')
            && ! str_contains((string) $request['text'], 'Intermediate'));
    }

    public function test_one_chat_failure_does_not_change_other_publication_retry_state(): void
    {
        Queue::fake();
        $event = Event::factory()->create();
        $first = TelegramEventPublication::query()->create([
            'event_id' => $event->id, 'chat_id' => '-1001111111111', 'status' => 'pending',
        ]);
        $second = TelegramEventPublication::query()->create([
            'event_id' => $event->id, 'chat_id' => '-1002222222222', 'status' => 'pending',
        ]);
        Http::fake(fn ($request) => (string) $request['chat_id'] === '-1001111111111'
            ? Http::response(['ok' => false], 502)
            : Http::response(['ok' => true, 'result' => ['message_id' => 602]]));

        try {
            app()->call([new SyncTelegramEventPublicationJob($event->id, 'change', $first->id), 'handle']);
            $this->fail('Expected failure for the first chat.');
        } catch (\App\Modules\Telegram\Infrastructure\Exceptions\TelegramBotApiException) {
            $this->assertSame('failed', $first->fresh()->status);
            $this->assertSame('pending', $second->fresh()->status);
        }

        app()->call([new SyncTelegramEventPublicationJob($event->id, 'change', $second->id), 'handle']);
        $this->assertSame(602, $second->fresh()->message_id);
        app()->call([new SyncTelegramEventPublicationJob($event->id, 'change', $first->id), 'handle']);
        Http::assertSentCount(2);
    }

    public function test_publication_job_cannot_sync_row_from_another_event(): void
    {
        Queue::fake();
        Http::fake();
        $event = Event::factory()->create();
        $other = Event::factory()->create();
        $publication = TelegramEventPublication::query()->create([
            'event_id' => $other->id, 'chat_id' => '-1001111111111', 'status' => 'pending',
        ]);

        app()->call([new SyncTelegramEventPublicationJob($event->id, 'change', $publication->id), 'handle']);

        Http::assertNothingSent();
        $this->assertSame('pending', $publication->fresh()->status);
    }

    public function test_free_venue_with_inherited_booking_requirement_has_no_rental_requirement_in_post(): void
    {
        $event = Event::factory()->create(['venue_court_id' => null]);
        $event->venue->forceFill([
            'requires_booking' => null,
            'requires_payment' => false,
            'requires_booking_approval' => false,
        ])->save();

        $event->unsetRelation('venue')->setRelation('booking', null)->setRelation('sourceBooking', null);
        $builder = app(\App\Modules\Telegram\Application\Services\TelegramEventMessageBuilder::class);
        $this->assertStringContainsString('Аренда не требуется', $builder->text($event));
    }


    public function test_inherited_court_booking_requirement_uses_active_paid_policy(): void
    {
        $event = Event::factory()->create(['venue_court_id' => null]);
        $venue = $event->venue;
        $venue->forceFill([
            'requires_booking' => null,
            'requires_payment' => false,
            'requires_booking_approval' => false,
        ])->save();
        $court = VenueCourt::query()->create([
            'venue_id' => $venue->id,
            'name' => 'Основной зал', 'alias' => 'main-court',
            'sort_order' => 20, 'is_primary' => true,
            'supports_halves' => false, 'allows_whole' => true, 'allows_halves' => false,
        ]);
        $court->forceFill(['requires_booking' => null, 'requires_payment' => null])->save();
        $event->forceFill(['venue_court_id' => $court->id])->save();

        VenueBookingPolicy::query()->create([
            'venue_id' => $venue->id,
            'version' => 1, 'active_marker' => true, 'is_enabled' => true,
            'allows_whole' => true, 'allows_halves' => false,
            'minimum_duration_minutes' => 60, 'maximum_duration_minutes' => 240,
            'time_step_minutes' => 30, 'minimum_lead_time_minutes' => 0,
            'maximum_advance_days' => 90, 'currency' => 'RUB',
            'whole_price_per_step_minor' => 500, 'half_price_per_step_minor' => 300,
            'hold_duration_minutes' => 30, 'requires_payment' => true,
            'payment_window_minutes' => 30, 'quote_validity_minutes' => 15,
            'published_by_user_id' => User::factory()->create()->id,
            'published_at' => now(),
        ]);

        $event->unsetRelation('court')->unsetRelation('venue')
            ->setRelation('booking', null)->setRelation('sourceBooking', null);
        $text = app(\App\Modules\Telegram\Application\Services\TelegramEventMessageBuilder::class)->text($event);
        $this->assertStringContainsString('Аренда не подтверждена', $text);
        $this->assertStringNotContainsString('Аренда не требуется', $text);
    }

    public function test_event_publications_are_prepared_for_each_selected_chat(): void
    {
        Queue::fake();
        $event = Event::factory()->create();
        $firstChat = TelegramChat::query()->create([
            'telegram_chat_id' => -1001111111111,
            'title' => 'Первый чат',
            'type' => 'supergroup',
            'is_active' => true,
            'publishes_coordination' => true,
            'publishes_events' => true,
        ]);
        $secondChat = TelegramChat::query()->create([
            'telegram_chat_id' => -1002222222222,
            'title' => 'Второй чат',
            'type' => 'supergroup',
            'is_active' => true,
            'publishes_coordination' => true,
            'publishes_events' => true,
        ]);

        app(PrepareTelegramEventPublicationsHandler::class)->handle(
            $event,
            [$firstChat->id, $secondChat->id],
        );

        $this->assertDatabaseHas('telegram_event_publications', [
            'event_id' => $event->id,
            'chat_id' => '-1001111111111',
            'status' => 'pending',
        ]);
        $this->assertDatabaseHas('telegram_event_publications', [
            'event_id' => $event->id,
            'chat_id' => '-1002222222222',
            'status' => 'pending',
        ]);
        $this->assertSame(2, TelegramEventPublication::query()->where('event_id', $event->id)->count());
    }

    public function test_webhook_requires_secret_and_queues_callback_processing(): void
    {
        Queue::fake();
        $callback = $this->callbackPayload(10);

        $this->postJson(route('integrations.telegram.webhook'), ['callback_query' => $callback])
            ->assertForbidden();

        $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'webhook-test-secret')
            ->postJson(route('integrations.telegram.webhook'), ['callback_query' => $callback])
            ->assertOk()
            ->assertJson(['ok' => true]);

        Queue::assertPushed(
            ProcessTelegramCallbackJob::class,
            fn (ProcessTelegramCallbackJob $job): bool => $job->callback['id'] === 'callback-1',
        );
    }

    public function test_webhook_queues_private_bot_message_processing(): void
    {
        Queue::fake();
        $message = [
            'message_id' => 102,
            'from' => ['id' => 777],
            'chat' => ['id' => 777, 'type' => 'private'],
            'text' => '/start login_'.str_repeat('a', 43),
        ];

        $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'webhook-test-secret')
            ->postJson(route('integrations.telegram.webhook'), ['message' => $message])
            ->assertOk();

        Queue::assertPushed(
            ProcessTelegramMessageJob::class,
            fn (ProcessTelegramMessageJob $job): bool => $job->message['message_id'] === 102,
        );
    }

    public function test_event_change_queues_immediate_sync_and_start_refresh(): void
    {
        Queue::fake();
        $event = Event::factory()->create();

        event(new EventChanged($event->id));

        Queue::assertPushed(
            SyncTelegramEventPublicationJob::class,
            2,
        );
        Queue::assertPushed(
            SyncTelegramEventPublicationJob::class,
            fn (SyncTelegramEventPublicationJob $job): bool => $job->eventId === $event->id
                && $job->delay !== null,
        );
    }

    public function test_linked_telegram_user_can_join_and_leave_event_idempotently(): void
    {
        Queue::fake();
        Http::fake([
            'https://api.telegram.org/bot123456:test-token/answerCallbackQuery' => Http::response([
                'ok' => true,
                'result' => true,
            ]),
        ]);
        $event = Event::factory()->create(['max_participants' => 2]);
        $user = User::factory()->create();
        TelegramAccount::query()->create([
            'user_id' => $user->id,
            'telegram_user_id' => 777,
        ]);
        TelegramEventPublication::query()->create([
            'event_id' => $event->id,
            'chat_id' => '-1002136558099',
            'message_id' => 501,
            'status' => 'published',
        ]);

        $join = $this->callbackPayload($event->id, 'join');
        app(HandleEventParticipationCallback::class)->handle($join);
        app(HandleEventParticipationCallback::class)->handle($join);

        $this->assertDatabaseHas('event_participants', [
            'event_id' => $event->id,
            'user_id' => $user->id,
            'status' => EventParticipantStatusEnum::CONFIRMED->value,
        ]);
        $this->assertSame(1, $event->participants()->where('user_id', $user->id)->count());

        app(HandleEventParticipationCallback::class)->handle($this->callbackPayload($event->id, 'leave'));
        app(HandleEventParticipationCallback::class)->handle($this->callbackPayload($event->id, 'leave'));

        $this->assertDatabaseHas('event_participants', [
            'event_id' => $event->id,
            'user_id' => $user->id,
            'status' => EventParticipantStatusEnum::LEFT->value,
        ]);

        Http::assertSent(fn ($request): bool => $request->url()
            === 'https://api.telegram.org/bot123456:test-token/answerCallbackQuery');
    }

    public function test_unlinked_telegram_user_is_created_and_joined_from_chat_callback(): void
    {
        Queue::fake();
        Http::fake([
            'https://api.telegram.org/bot123456:test-token/answerCallbackQuery' => Http::response([
                'ok' => true,
                'result' => true,
            ]),
        ]);
        $event = Event::factory()->create();
        TelegramEventPublication::query()->create([
            'event_id' => $event->id,
            'chat_id' => '-1002136558099',
            'message_id' => 501,
            'status' => 'published',
        ]);

        app(HandleEventParticipationCallback::class)->handle($this->callbackPayload($event->id));

        $user = User::query()->where('username', 'tg_777')->firstOrFail();

        $this->assertSame(UserRegistrationChannelEnum::TELEGRAM_CHAT, $user->registration_channel);
        $this->assertDatabaseHas('telegram_accounts', [
            'telegram_user_id' => 777,
            'user_id' => $user->id,
            'username' => 'chat_player',
        ]);
        $this->assertDatabaseHas('contacts', [
            'contactable_type' => 'user',
            'contactable_id' => $user->id,
            'type' => 'telegram',
            'value' => '777',
        ]);
        $this->assertDatabaseHas('event_participants', [
            'event_id' => $event->id,
            'user_id' => $user->id,
            'status' => EventParticipantStatusEnum::CONFIRMED->value,
        ]);
        Http::assertSent(fn ($request): bool => $request['show_alert'] === false
            && str_contains($request['text'], 'Аккаунт MSKBA создан'));
    }

    public function test_unlinked_telegram_user_can_decline_and_response_is_saved(): void
    {
        Queue::fake();
        Http::fake([
            'https://api.telegram.org/bot123456:test-token/answerCallbackQuery' => Http::response([
                'ok' => true,
                'result' => true,
            ]),
        ]);
        $event = Event::factory()->create();
        TelegramEventPublication::query()->create([
            'event_id' => $event->id,
            'chat_id' => '-1002136558099',
            'message_id' => 501,
            'status' => 'published',
        ]);

        app(HandleEventParticipationCallback::class)->handle($this->callbackPayload($event->id, 'leave'));

        $user = User::query()->where('username', 'tg_777')->firstOrFail();

        $this->assertDatabaseHas('event_participants', [
            'event_id' => $event->id,
            'user_id' => $user->id,
            'status' => EventParticipantStatusEnum::LEFT->value,
        ]);
        Http::assertSent(fn ($request): bool => str_contains($request['text'], 'Жаль. Тогда в следующий раз!')
            && str_contains($request['text'], 'Аккаунт MSKBA создан'));
    }

    public function test_full_event_rejects_telegram_participation(): void
    {
        Queue::fake();
        Http::fake([
            'https://api.telegram.org/bot123456:test-token/answerCallbackQuery' => Http::response([
                'ok' => true,
                'result' => true,
            ]),
        ]);
        $event = Event::factory()->create(['max_participants' => 1]);
        $organizer = User::factory()->create();
        $participant = User::factory()->create();
        $event->participants()->create([
            'user_id' => $organizer->id,
            'role' => EventParticipantRoleEnum::ORGANIZER,
            'status' => EventParticipantStatusEnum::CONFIRMED,
        ]);
        TelegramAccount::query()->create([
            'user_id' => $participant->id,
            'telegram_user_id' => 777,
        ]);
        TelegramEventPublication::query()->create([
            'event_id' => $event->id,
            'chat_id' => '-1002136558099',
            'message_id' => 501,
            'status' => 'published',
        ]);

        app(HandleEventParticipationCallback::class)->handle($this->callbackPayload($event->id));

        $this->assertDatabaseMissing('event_participants', [
            'event_id' => $event->id,
            'user_id' => $participant->id,
        ]);
        Http::assertSent(fn ($request): bool => $request['show_alert'] === true
            && $request['text'] === 'Все места на мероприятии уже заняты.');
    }

    public function test_disabled_transport_does_not_change_remote_webhook_even_with_credentials(): void
    {
        config(['telegram.updates_transport' => 'disabled']);
        Http::fake();

        $this->artisan('telegram:configure-updates', [
            '--url' => 'https://dev.mskba.ru/api/integrations/telegram/webhook',
        ])
            ->expectsOutputToContain('Telegram updates are disabled')
            ->assertSuccessful();

        Http::assertNothingSent();
    }

    public function test_disabled_transport_rejects_even_validly_signed_webhook_updates(): void
    {
        config(['telegram.updates_transport' => 'disabled']);
        Queue::fake();

        $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'webhook-test-secret')
            ->postJson(route('integrations.telegram.webhook'), [
                'update_id' => 9001,
                'callback_query' => $this->callbackPayload(10),
            ])
            ->assertForbidden();

        Queue::assertNothingPushed();
    }

    public function test_webhook_configuration_command_registers_callback_updates(): void
    {
        Http::fake([
            'https://api.telegram.org/bot123456:test-token/setWebhook' => Http::response([
                'ok' => true,
                'result' => true,
            ]),
        ]);

        $this->artisan('telegram:configure-updates')
            ->expectsOutputToContain('Telegram webhook configured:')
            ->assertSuccessful();

        Http::assertSent(fn ($request): bool => $request['url'] === route('integrations.telegram.webhook')
            && $request['secret_token'] === 'webhook-test-secret'
            && $request['allowed_updates'] === ['callback_query', 'message', 'message_reaction', 'message_reaction_count', 'poll_answer']);
    }

    public function test_polling_configuration_removes_webhook_without_dropping_updates(): void
    {
        config(['telegram.updates_transport' => 'polling']);
        Http::fake([
            'https://api.telegram.org/bot123456:test-token/deleteWebhook' => Http::response([
                'ok' => true,
                'result' => true,
            ]),
        ]);

        $this->artisan('telegram:configure-updates')
            ->expectsOutputToContain('Telegram long polling configured')
            ->assertSuccessful();

        Http::assertSent(fn ($request): bool => $request->url()
            === 'https://api.telegram.org/bot123456:test-token/deleteWebhook'
            && $request['drop_pending_updates'] === false);
    }

    public function test_long_polling_queues_telegram_callback(): void
    {
        config([
            'telegram.updates_transport' => 'polling',
            'telegram.polling_timeout' => 1,
        ]);
        Queue::fake();
        Http::fake([
            'https://api.telegram.org/bot123456:test-token/getUpdates' => Http::response([
                'ok' => true,
                'result' => [[
                    'update_id' => 9001,
                    'callback_query' => $this->callbackPayload(10),
                ]],
            ]),
        ]);

        $this->artisan('telegram:poll-updates', ['--once' => true])
            ->expectsOutput('Telegram updates processed: 1')
            ->assertSuccessful();

        Queue::assertPushed(
            ProcessTelegramCallbackJob::class,
            fn (ProcessTelegramCallbackJob $job): bool => $job->callback['id'] === 'callback-1',
        );
        $this->assertSame(9002, (int) Cache::get('telegram:updates:offset'));
    }

    /** @return array<string, mixed> */
    private function callbackPayload(int $eventId, string $action = 'join'): array
    {
        return [
            'id' => 'callback-1',
            'from' => [
                'id' => 777,
                'username' => 'chat_player',
                'first_name' => 'Chat',
                'last_name' => 'Player',
                'language_code' => 'ru',
            ],
            'message' => [
                'message_id' => 501,
                'chat' => ['id' => -1002136558099],
            ],
            'data' => "event:{$eventId}:{$action}",
        ];
    }
}
