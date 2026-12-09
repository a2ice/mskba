<?php

namespace Tests\Feature\Telegram;

use App\Modules\Event\Domain\Models\Event;
use App\Modules\Event\Domain\Enums\EventTypeEnum;
use App\Modules\Telegram\Domain\Enums\TelegramEventPublicationMode;
use App\Modules\Telegram\Domain\Models\TelegramEventPublication;
use App\Modules\Telegram\Infrastructure\Exceptions\TelegramBotApiException;
use App\Modules\Telegram\Infrastructure\Services\TelegramBotApiClient;
use App\Modules\Telegram\Infrastructure\Services\TelegramEventPollPublisher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

final class TelegramEventPollPublisherTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        config([
            'telegram.bot_token' => '123456:poll-test',
            'telegram.main_chat_id' => '-100123',
            'telegram.api_ip' => null,
            'telegram.http_proxy' => null,
        ]);
    }

    public function test_card_only_is_default_and_never_sends_poll(): void
    {
        Http::fake();
        $publication = $this->publication();

        $this->assertSame(TelegramEventPublicationMode::CARD, $publication->fresh()->mode);
        $this->assertNull($this->publish($publication));
        $this->assertDatabaseCount('telegram_event_polls', 0);
        Http::assertNothingSent();
    }

    public function test_native_poll_is_nonanonymous_single_choice_and_sent_only_once(): void
    {
        Http::fake(['*/sendPoll' => Http::response([
            'ok' => true, 'result' => ['message_id' => 502, 'poll' => ['id' => 'poll-123']],
        ])]);
        $publication = $this->publication(TelegramEventPublicationMode::CARD_WITH_POLL);

        $poll = $this->publish($publication);
        $this->assertSame('poll-123', $poll->poll_id);
        $this->assertSame(502, $poll->message_id);
        $this->assertSame('open', $poll->status);
        $this->assertSame($poll->id, $this->publish($publication)->id);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request): bool =>
            $request['is_anonymous'] === false
            && $request['allows_multiple_answers'] === false
            && $request['allows_revoting'] === true
            && $request['shuffle_options'] === false
            && $request['allow_adding_options'] === false
            && $request['options'] === [['text' => 'Пойду'], ['text' => 'Не пойду'], ['text' => 'Подумаю']]
            && $request['reply_parameters']['message_id'] === 501);
    }

    public function test_uncertain_poll_send_is_never_repeated(): void
    {
        Http::fake(['*/sendPoll' => Http::response(['ok' => false], 502)]);
        $publication = $this->publication(TelegramEventPublicationMode::CARD_WITH_POLL);

        try {
            $this->publish($publication);
            $this->fail('Expected uncertain send.');
        } catch (TelegramBotApiException) {
            $this->assertNotNull($publication->polls()->sole()->send_started_at);
        }

        $this->assertSame('unknown', $this->publish($publication)->status);
        Http::assertSentCount(1);
    }

    public function test_poll_requires_existing_published_card_and_future_event(): void
    {
        Http::fake();
        $publication = $this->publication(TelegramEventPublicationMode::CARD_WITH_POLL);
        $publication->update(['message_id' => null]);
        $this->assertNull($this->publish($publication));
        $publication->update(['message_id' => 501]);
        $publication->event->forceFill(['starts_at' => now()->subHour()])->save();
        $this->assertNull($this->publish($publication));
        Http::assertNothingSent();
    }

    public function test_explicit_rejection_retries_without_creating_new_generation(): void
    {
        Http::fake(['*/sendPoll' => Http::sequence()
            ->push(['ok' => false, 'error_code' => 400, 'description' => 'Bad Request'], 400)
            ->push(['ok' => true, 'result' => ['message_id' => 502, 'poll' => ['id' => 'poll-123']]])]);
        $publication = $this->publication(TelegramEventPublicationMode::CARD_WITH_POLL);

        try {
            $this->publish($publication);
            $this->fail('Expected rejected send.');
        } catch (TelegramBotApiException) {
            $this->assertNull($publication->polls()->sole()->send_started_at);
        }

        $this->assertSame('open', $this->publish($publication)->status);
        $this->assertSame(1, $publication->polls()->count());
        Http::assertSentCount(2);
    }

    public function test_sender_rechecks_current_eligibility_after_card_was_published(): void
    {
        Http::fake();
        $publication = $this->publication(TelegramEventPublicationMode::CARD_WITH_POLL);
        $publication->event->update(['is_paid' => true]);

        $this->assertNull($this->publish($publication));
        $this->assertDatabaseCount('telegram_event_polls', 0);
        Http::assertNothingSent();
    }

    private function publication(TelegramEventPublicationMode $mode = TelegramEventPublicationMode::CARD): TelegramEventPublication
    {
        $event = Event::factory()->create([
            'type' => EventTypeEnum::TRAINING, 'time_confirmed' => true, 'is_paid' => false,
            'total_cost_minor' => 0, 'participant_cost_minor' => 0,
            'starts_at' => now()->addHours(2), 'ends_at' => now()->addHours(4),
        ]);
        return TelegramEventPublication::query()->create([
            'event_id' => $event->id, 'chat_id' => '-100123',
            'mode' => $mode, 'message_id' => 501, 'status' => 'published',
        ]);
    }

    private function publish(TelegramEventPublication $publication): ?\App\Modules\Telegram\Domain\Models\TelegramEventPoll
    {
        return app(TelegramEventPollPublisher::class)->publish($publication->id, app(TelegramBotApiClient::class));
    }
}
