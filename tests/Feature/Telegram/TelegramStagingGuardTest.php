<?php

namespace Tests\Feature\Telegram;

use App\Modules\Telegram\Infrastructure\Exceptions\TelegramBotApiException;
use App\Modules\Telegram\Infrastructure\Services\TelegramBotApiClient;
use App\Modules\Telegram\Infrastructure\Services\TelegramStagingGuard;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class TelegramStagingGuardTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.env' => 'staging',
            'app.url' => 'https://dev.mskba.ru',
            'telegram.bot_token' => '123456:test-token',
            'telegram.staging.bot_id' => '123456',
            'telegram.staging.allowed_chat_ids' => '-100123, 777',
            'telegram.updates_transport' => 'webhook',
            'telegram.webhook_secret' => 'test-secret',
        ]);
    }

    public function test_unpinned_bot_cannot_make_any_request(): void
    {
        config(['telegram.bot_token' => '987654:other-token']);
        Http::fake();
        $client = app(TelegramBotApiClient::class);

        $this->assertFalse($client->isBotConfigured());

        try {
            $client->call('getMe');
            $this->fail('An unpinned bot must not reach the network.');
        } catch (TelegramBotApiException) {
            Http::assertNothingSent();
        }
    }

    public function test_staging_rejects_unapproved_group_and_private_recipients(): void
    {
        Http::fake();
        $client = app(TelegramBotApiClient::class);

        foreach ([-100999, 888] as $chatId) {
            try {
                $client->call('sendMessage', ['chat_id' => $chatId, 'text' => 'test']);
                $this->fail('An unapproved recipient must not reach the network.');
            } catch (TelegramBotApiException) {
                Http::assertNothingSent();
            }
        }
    }

    public function test_approved_destination_can_be_used_only_after_webhook_transport_is_enabled(): void
    {
        Http::fake(['*' => Http::response(['ok' => true, 'result' => []])]);
        $client = app(TelegramBotApiClient::class);
        config(['telegram.updates_transport' => 'disabled']);

        try {
            $client->call('sendMessage', ['chat_id' => -100123, 'text' => 'test']);
            $this->fail('Disabled transport must block staging sends.');
        } catch (TelegramBotApiException) {
            Http::assertNothingSent();
        }

        $client->call('getMe');
        config(['telegram.updates_transport' => 'webhook']);
        $client->call('sendMessage', ['chat_id' => -100123, 'text' => 'test']);
        Http::assertSentCount(2);
    }

    public function test_staging_webhook_and_polling_are_restricted(): void
    {
        Http::fake();
        $client = app(TelegramBotApiClient::class);

        foreach ([
            ['setWebhook', ['url' => 'https://mskba.ru/api/integrations/telegram/webhook', 'secret_token' => 'test-secret']],
            ['deleteWebhook', []],
            ['getUpdates', []],
        ] as [$method, $payload]) {
            try {
                $client->call($method, $payload);
                $this->fail('Unsafe staging update transport operation.');
            } catch (TelegramBotApiException) {
                Http::assertNothingSent();
            }
        }
    }

    public function test_incoming_staging_updates_require_approved_chat(): void
    {
        $this->assertTrue(TelegramStagingGuard::allowsUpdate(['message' => ['chat' => ['id' => -100123]]]));
        $this->assertTrue(TelegramStagingGuard::allowsUpdate(['callback_query' => ['message' => ['chat' => ['id' => 777]]]]));
        $this->assertFalse(TelegramStagingGuard::allowsUpdate(['message' => ['chat' => ['id' => -100999]]]));
        $this->assertFalse(TelegramStagingGuard::allowsUpdate(['callback_query' => ['id' => 'inline']]));
        $this->assertFalse(TelegramStagingGuard::allowsUpdate([
            'message' => ['chat' => ['id' => -100123]],
            'callback_query' => ['message' => ['chat' => ['id' => -100999]]],
        ]));
        config(['telegram.staging.allowed_chat_ids' => '']);
        $this->assertFalse(TelegramStagingGuard::allowsUpdate(['message' => ['chat' => ['id' => -100123]]]));
    }

    public function test_production_is_not_subject_to_dev_pins(): void
    {
        config(['app.env' => 'production', 'telegram.staging.bot_id' => null]);
        Http::fake(['*' => Http::response(['ok' => true, 'result' => []])]);

        app(TelegramBotApiClient::class)->call('sendMessage', ['chat_id' => -100999, 'text' => 'test']);
        Http::assertSentCount(1);
    }
}
