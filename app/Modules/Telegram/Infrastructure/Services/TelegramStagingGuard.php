<?php

namespace App\Modules\Telegram\Infrastructure\Services;

use App\Modules\Telegram\Domain\Models\TelegramEventPoll;
use App\Modules\Telegram\Infrastructure\Exceptions\TelegramBotApiException;

/** Server-owned, fail-closed staging boundary; editable DB settings cannot change the pins. */
final class TelegramStagingGuard
{
    private const DEV_URL = 'https://dev.mskba.ru';

    public static function hasPinnedIdentity(): bool
    {
        if (! self::isStaging()) {
            return true;
        }

        $id = (string) config('telegram.staging.bot_id');
        $token = (string) config('telegram.bot_token');

        return config('app.url') === self::DEV_URL
            && preg_match('/\A[1-9][0-9]*\z/', $id) === 1
            && preg_match('/\A[0-9]+:[A-Za-z0-9_-]+\z/', $token) === 1
            && str_starts_with($token, $id.':');
    }

    /** @param array<string, mixed> $payload */
    public static function assertMethodAllowed(string $method, array $payload): void
    {
        if (! self::isStaging()) {
            return;
        }

        if (! self::hasPinnedIdentity()) {
            throw new TelegramBotApiException('DEV Telegram bot identity is not pinned.', definitelyRejected: true);
        }

        if (in_array($method, ['getMe', 'getWebhookInfo'], true)) {
            return;
        }

        if (in_array($method, ['getChat', 'getChatMember'], true)
            && self::allowsChat($payload['chat_id'] ?? null)) {
            return;
        }

        if (config('telegram.updates_transport') !== 'webhook' || self::allowedChats() === []) {
            throw new TelegramBotApiException('DEV Telegram transport is not enabled.', definitelyRejected: true);
        }

        if ($method === 'setWebhook'
            && ($payload['url'] ?? null) === self::DEV_URL.'/api/integrations/telegram/webhook'
            && filled(config('telegram.webhook_secret'))
            && ($payload['secret_token'] ?? null) === config('telegram.webhook_secret')) {
            return;
        }

        if (in_array($method, [
            'sendMessage', 'editMessageText', 'deleteMessage', 'sendPhoto',
            'editMessageCaption', 'editMessageMedia', 'editMessageReplyMarkup',
            'pinChatMessage', 'unpinChatMessage', 'sendPoll', 'stopPoll',
        ], true) && self::allowsChat($payload['chat_id'] ?? null)) {
            return;
        }

        if ($method === 'getUserProfilePhotos' && self::allowsChat($payload['user_id'] ?? null)) {
            return;
        }

        if (in_array($method, ['answerCallbackQuery', 'getFile', 'downloadFile'], true)) {
            return;
        }

        throw new TelegramBotApiException('DEV Telegram method or destination is not allowed.', definitelyRejected: true);
    }

    /** @param array<string, mixed> $update */
    public static function allowsUpdate(array $update): bool
    {
        if (! self::isStaging()) {
            return true;
        }

        if (! self::hasPinnedIdentity() || config('telegram.updates_transport') !== 'webhook') {
            return false;
        }

        $paths = [
            'callback_query.message.chat.id',
            'message.chat.id',
            'message_reaction.chat.id',
            'message_reaction_count.chat.id',
        ];

        // Reject mixed/malformed updates rather than letting an allowed chat authorize another payload.
        $count = 0;
        foreach ($paths as $path) {
            $type = explode('.', $path)[0];
            if (array_key_exists($type, $update)) {
                if (! self::allowsChat(data_get($update, $path))) {
                    return false;
                }
                $count++;
            }
        }

        if (array_key_exists('poll_answer', $update)) {
            if ($count !== 0) {
                return false;
            }

            $pollId = data_get($update, 'poll_answer.poll_id');
            $voterId = data_get($update, 'poll_answer.user.id');
            if (! is_string($pollId) || $pollId === '' || strlen($pollId) > 128
                || ! is_int($voterId) || $voterId <= 0 || ! self::allowsChat($voterId)) {
                return false;
            }

            $poll = TelegramEventPoll::query()->with('publication')
                ->where('poll_id', $pollId)
                ->where('bot_id', (string) config('telegram.staging.bot_id'))->first();

            return $poll !== null
                ? self::allowsPollTarget($poll->publication?->chat_id, $voterId)
                : self::mayRetryEarlyPoll((string) config('telegram.staging.bot_id'), $voterId);
        }

        return $count === 1;
    }

    public static function allowsPollTarget(mixed $chatId, int $voterId): bool
    {
        return ! self::isStaging() || (self::hasPinnedIdentity()
            && config('telegram.updates_transport') === 'webhook'
            && self::allowsChat($chatId) && self::allowsChat($voterId));
    }

    /** Only defer a signed early update during a bounded plausible send window. */
    public static function mayRetryEarlyPoll(string $botId, int $voterId): bool
    {
        $query = TelegramEventPoll::query()->where('bot_id', $botId)->whereNull('poll_id')
            ->where('status', 'sending')->where('send_started_at', '>', now()->subMinute());
        if (self::isStaging()) {
            if (! self::hasPinnedIdentity() || ! self::allowsChat($voterId)
                || config('telegram.updates_transport') !== 'webhook') {
                return false;
            }
            $query->whereHas('publication', fn ($q) => $q->whereIn('chat_id', self::allowedChats()));
        }

        return $query->exists();
    }

    private static function isStaging(): bool
    {
        return config('app.env') === 'staging';
    }

    private static function allowsChat(mixed $id): bool
    {
        return (is_int($id) || is_string($id))
            && in_array((string) $id, self::allowedChats(), true);
    }

    /** @return list<string> */
    private static function allowedChats(): array
    {
        return array_values(array_filter(
            array_map('trim', explode(',', (string) config('telegram.staging.allowed_chat_ids'))),
            static fn (string $id): bool => preg_match('/\A-?[1-9][0-9]*\z/', $id) === 1,
        ));
    }
}
