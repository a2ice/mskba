<?php

namespace Tests\Feature\Telegram;

use App\Modules\Telegram\Infrastructure\Exceptions\TelegramBotApiException;
use App\Modules\Telegram\Infrastructure\Services\TelegramBotApiClient;
use App\Modules\Telegram\Infrastructure\Services\TelegramEventPublicationTransport;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class TelegramEventPublicationTransportTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'telegram.bot_token' => '123456:transport-test',
            'telegram.api_ip' => null,
            'telegram.http_proxy' => null,
        ]);
    }

    public function test_circuit_opens_after_three_failures_and_recovers_with_one_probe(): void
    {
        Http::fake(['*' => Http::sequence()
            ->push(['ok' => false], 502)
            ->push(['ok' => false], 503)
            ->push(['ok' => false], 502)
            ->push(['ok' => false], 502)
            ->push(['ok' => true, 'result' => true])
            ->push(['ok' => true, 'result' => true])]);
        $transport = app(TelegramEventPublicationTransport::class);
        $client = app(TelegramBotApiClient::class);

        for ($i = 0; $i < 3; $i++) {
            try {
                $transport->call($client, 'editMessageText', []);
                $this->fail('Expected network failure.');
            } catch (TelegramBotApiException $exception) {
                $this->assertTrue($exception->transportFailure);
            }
        }

        try {
            $transport->call($client, 'editMessageText', []);
            $this->fail('Expected open circuit.');
        } catch (TelegramBotApiException $exception) {
            $this->assertTrue($exception->deferred);
            $this->assertGreaterThan(0, $exception->retryAfterSeconds);
        }
        Http::assertSentCount(3);

        $this->travel(61)->seconds();
        try {
            $transport->call($client, 'editMessageText', []);
            $this->fail('Expected failed recovery probe.');
        } catch (TelegramBotApiException $exception) {
            $this->assertTrue($exception->transportFailure);
        }
        try {
            $transport->call($client, 'editMessageText', []);
            $this->fail('Expected renewed cooldown.');
        } catch (TelegramBotApiException $exception) {
            $this->assertTrue($exception->deferred);
        }
        Http::assertSentCount(4);

        $this->travel(61)->seconds();
        $transport->call($client, 'editMessageText', []);
        $transport->call($client, 'editMessageText', []);
        Http::assertSentCount(6);
    }

    public function test_rate_limit_without_retry_after_uses_fallback_and_other_bot_api_calls_are_not_blocked(): void
    {
        Http::fake(['*' => Http::sequence()
            ->push(['ok' => false, 'error_code' => 429], 429)
            ->push(['ok' => true, 'result' => true])]);
        $transport = app(TelegramEventPublicationTransport::class);
        $client = app(TelegramBotApiClient::class);

        try {
            $transport->call($client, 'sendMessage', []);
            $this->fail('Expected rate limit.');
        } catch (TelegramBotApiException $exception) {
            $this->assertSame(30, $exception->retryAfterSeconds);
            $this->assertTrue($exception->definitelyRejected);
        }

        $client->call('answerCallbackQuery', []);
        Http::assertSentCount(2);
    }

    public function test_cooldown_does_not_cross_bot_identity(): void
    {
        Http::fake(['*' => Http::sequence()
            ->push(['ok' => false, 'error_code' => 429, 'parameters' => ['retry_after' => 60]], 429)
            ->push(['ok' => true, 'result' => true])]);
        $transport = app(TelegramEventPublicationTransport::class);
        $client = app(TelegramBotApiClient::class);

        try {
            $transport->call($client, 'sendMessage', []);
            $this->fail('Expected rate limit.');
        } catch (TelegramBotApiException $exception) {
            $this->assertSame(60, $exception->retryAfterSeconds);
        }

        config(['telegram.bot_token' => '987654:other-test']);
        $transport->call($client, 'sendMessage', []);
        Http::assertSentCount(2);
    }
}
