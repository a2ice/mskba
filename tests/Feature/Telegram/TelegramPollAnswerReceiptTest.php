<?php

namespace Tests\Feature\Telegram;

use App\Modules\Event\Domain\Models\Event;
use App\Modules\Telegram\Application\UseCases\RecordTelegramPollAnswer;
use App\Modules\Telegram\Domain\Enums\TelegramEventPublicationMode;
use App\Modules\Telegram\Domain\Models\TelegramEventPoll;
use App\Modules\Telegram\Domain\Models\TelegramEventPublication;
use App\Modules\Telegram\Infrastructure\Services\TelegramUpdatesPoller;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

final class TelegramPollAnswerReceiptTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        config([
            'telegram.bot_token' => '123456:receipt-test',
            'telegram.main_chat_id' => '-100123',
            'telegram.webhook_secret' => 'receipt-secret',
            'telegram.updates_transport' => 'webhook',
            'telegram.api_ip' => null,
            'telegram.http_proxy' => null,
        ]);
        Cache::forget('telegram:updates:offset');
    }

    public function test_signed_webhook_records_one_receipt_and_does_not_change_participants(): void
    {
        Http::fake();
        $poll = $this->poll();
        $answer = ['update_id' => 100, 'poll_answer' => $this->answer()];
        $usersBefore = DB::table('users')->count();
        $participantsBefore = DB::table('event_participants')->count();

        $this->postJson(route('integrations.telegram.webhook'), $answer)->assertForbidden();
        $this->assertDatabaseCount('telegram_event_poll_receipts', 0);

        for ($i = 0; $i < 2; $i++) {
            $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'receipt-secret')
                ->postJson(route('integrations.telegram.webhook'), $answer)->assertOk();
        }

        $this->assertDatabaseCount('telegram_event_poll_receipts', 1);
        $this->assertDatabaseHas('telegram_event_poll_votes', [
            'event_poll_id' => $poll->id, 'telegram_user_id' => 777, 'option_index' => 0,
        ]);
        $this->assertSame($usersBefore, DB::table('users')->count());
        $this->assertSame($participantsBefore, DB::table('event_participants')->count());
        Http::assertNothingSent();
    }

    public function test_out_of_order_updates_cannot_overwrite_revote_or_retraction(): void
    {
        $poll = $this->poll();
        $handler = app(RecordTelegramPollAnswer::class);
        $handler->handle($this->answer([0]), 100);
        $handler->handle($this->answer([2]), 102);
        $handler->handle($this->answer([1]), 101);
        $this->assertDatabaseHas('telegram_event_poll_votes', [
            'event_poll_id' => $poll->id, 'update_id' => 102, 'option_index' => 2,
        ]);

        $handler->handle($this->answer([]), 103);
        $handler->handle($this->answer([0]), 100);
        $this->assertDatabaseCount('telegram_event_poll_receipts', 4);
        $this->assertDatabaseCount('telegram_event_poll_votes', 1);
        $this->assertDatabaseHas('telegram_event_poll_votes', [
            'event_poll_id' => $poll->id, 'update_id' => 103, 'option_index' => null,
        ]);
    }

    public function test_fresh_sequence_after_long_idle_gap_accepts_lower_update_id(): void
    {
        $poll = $this->poll();
        $handler = app(RecordTelegramPollAnswer::class);
        $handler->handle($this->answer([0]), 9000);
        $this->travel(8)->days();
        $handler->handle($this->answer([1]), 100);
        $handler->handle($this->answer([2]), 99);

        $this->assertDatabaseHas('telegram_event_poll_votes', [
            'event_poll_id' => $poll->id, 'epoch' => 2, 'update_id' => 100, 'option_index' => 1,
        ]);
    }

    public function test_unknown_closed_foreign_and_malformed_votes_are_ignored(): void
    {
        $poll = $this->poll();
        $handler = app(RecordTelegramPollAnswer::class);
        $handler->handle([...$this->answer(), 'poll_id' => 'unknown'], 100);
        $handler->handle($this->answer([0, 1]), 101);
        $handler->handle($this->answer([3]), 102);
        $handler->handle($this->answer(['0']), 103);
        $handler->handle([...$this->answer(), 'voter_chat' => ['id' => -100123]], 104);
        $handler->handle([...$this->answer(), 'user' => ['id' => 777, 'is_bot' => true]], 105);
        $handler->handle($this->answer(), 0);
        config(['telegram.bot_token' => '999999:other']);
        $handler->handle($this->answer(), 106);
        config(['telegram.bot_token' => '123456:receipt-test']);
        $poll->update(['status' => 'closed', 'closed_at' => now()]);
        $handler->handle($this->answer(), 107);

        $this->assertDatabaseCount('telegram_event_poll_receipts', 0);
        $this->assertDatabaseCount('telegram_event_poll_votes', 0);
    }

    public function test_staging_requires_both_poll_chat_and_voter_allowlisted(): void
    {
        $poll = $this->poll();
        config([
            'app.env' => 'staging', 'app.url' => 'https://dev.mskba.ru',
            'telegram.staging.bot_id' => '123456',
            'telegram.staging.allowed_chat_ids' => '-100123',
        ]);
        $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'receipt-secret')
            ->postJson(route('integrations.telegram.webhook'), [
                'update_id' => 100, 'poll_answer' => $this->answer(),
            ])->assertOk();
        $this->assertDatabaseCount('telegram_event_poll_receipts', 0);

        config(['telegram.staging.allowed_chat_ids' => '777']);
        app(RecordTelegramPollAnswer::class)->handle($this->answer(), 101);
        $this->assertDatabaseCount('telegram_event_poll_receipts', 0);

        config(['telegram.staging.allowed_chat_ids' => '-100123,777']);
        app(RecordTelegramPollAnswer::class)->handle($this->answer(), 102);
        $this->assertDatabaseHas('telegram_event_poll_votes', ['event_poll_id' => $poll->id, 'update_id' => 102]);
    }

    public function test_polling_saves_receipt_before_advancing_offset(): void
    {
        $poll = $this->poll();
        config(['telegram.updates_transport' => 'polling']);
        Http::fake(['*/getUpdates' => Http::response([
            'ok' => true, 'result' => [['update_id' => 200, 'poll_answer' => $this->answer()]],
        ])]);

        $this->assertSame(1, app(TelegramUpdatesPoller::class)->pollOnce());
        $this->assertDatabaseHas('telegram_event_poll_votes', ['event_poll_id' => $poll->id, 'update_id' => 200]);
        $this->assertSame(201, Cache::get('telegram:updates:offset'));
        Http::assertSent(fn ($request): bool => in_array('poll_answer', $request['allowed_updates'], true));
    }

    public function test_staging_early_vote_retries_until_poll_id_is_registered(): void
    {
        $poll = $this->poll();
        $poll->update(['poll_id' => null, 'message_id' => null, 'status' => 'sending',
            'send_started_at' => now()]);
        config([
            'app.env' => 'staging', 'app.url' => 'https://dev.mskba.ru',
            'telegram.staging.bot_id' => '123456',
            'telegram.staging.allowed_chat_ids' => '-100123,777',
        ]);
        $update = ['update_id' => 100, 'poll_answer' => $this->answer()];
        $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'receipt-secret')
            ->postJson(route('integrations.telegram.webhook'), $update)->assertStatus(503);
        $this->assertDatabaseCount('telegram_event_poll_receipts', 0);

        $poll->update(['poll_id' => 'poll-receipt', 'message_id' => 502,
            'status' => 'open', 'send_started_at' => null,
            'terms_hash' => str_repeat('a', 64)]);
        $this->postJson(route('integrations.telegram.webhook'), $update)->assertOk();
        $this->postJson(route('integrations.telegram.webhook'), $update)->assertOk();
        $this->assertDatabaseCount('telegram_event_poll_receipts', 1);
        $this->assertDatabaseHas('telegram_event_poll_votes', [
            'event_poll_id' => $poll->id, 'update_id' => 100, 'option_index' => 0,
        ]);
    }

    public function test_staging_unknown_poll_is_not_retried_after_send_window(): void
    {
        $poll = $this->poll();
        $poll->update(['poll_id' => null, 'message_id' => null, 'status' => 'sending',
            'send_started_at' => now()->subMinutes(2)]);
        config([
            'app.env' => 'staging', 'app.url' => 'https://dev.mskba.ru',
            'telegram.staging.bot_id' => '123456',
            'telegram.staging.allowed_chat_ids' => '-100123,777',
        ]);
        $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'receipt-secret')
            ->postJson(route('integrations.telegram.webhook'), [
                'update_id' => 100, 'poll_answer' => $this->answer(),
            ])->assertOk();
        $this->assertDatabaseCount('telegram_event_poll_receipts', 0);
    }

    public function test_started_event_rejects_late_native_mvp_vote_before_remote_stop(): void
    {
        $poll = $this->poll();
        $poll->update(['terms_hash' => str_repeat('a', 64)]);
        $poll->publication->event->forceFill([
            'starts_at' => now()->subMinute(), 'ends_at' => now()->addHour(),
        ])->save();
        $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'receipt-secret')
            ->postJson(route('integrations.telegram.webhook'), [
                'update_id' => 100, 'poll_answer' => $this->answer(),
            ])->assertOk();
        $this->assertDatabaseCount('telegram_event_poll_receipts', 0);
        $this->assertDatabaseCount('telegram_event_poll_votes', 0);
    }

    private function answer(array $options = [0]): array
    {
        return ['poll_id' => 'poll-receipt', 'user' => ['id' => 777, 'is_bot' => false], 'option_ids' => $options];
    }

    private function poll(): TelegramEventPoll
    {
        $event = Event::factory()->create(['starts_at' => now()->addDays(10)]);
        $publication = TelegramEventPublication::query()->create([
            'event_id' => $event->id, 'chat_id' => '-100123', 'message_id' => 501,
            'mode' => TelegramEventPublicationMode::CARD_WITH_POLL, 'status' => 'published',
        ]);

        return $publication->polls()->create([
            'generation' => 1, 'bot_id' => '123456', 'poll_id' => 'poll-receipt',
            'message_id' => 502, 'status' => 'open', 'published_at' => now(),
        ]);
    }
}
