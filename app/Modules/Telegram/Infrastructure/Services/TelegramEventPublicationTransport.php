<?php

namespace App\Modules\Telegram\Infrastructure\Services;

use App\Modules\Telegram\Infrastructure\Exceptions\TelegramBotApiException;
use Illuminate\Support\Facades\Cache;

/**
 * Backpressure for event cards only. Never sleeps or alters other Bot API consumers.
 */
final class TelegramEventPublicationTransport
{
    private const FAILURE_WINDOW = 60;

    private const COOLDOWN = 60;

    private const THRESHOLD = 3;

    /** @param array<string, mixed> $payload */
    public function call(TelegramBotApiClient $telegram, string $method, array $payload): array
    {
        $key = 'telegram:event-transport:'.hash('sha256', implode('|', [
            config('app.env'), config('app.url'), config('telegram.bot_token'),
        ]));
        // Serialize card calls across workers so only one post-cooldown probe runs.
        // TTL exceeds the Bot API client's default 15s request timeout.
        $lock = Cache::lock($key.':lock', 40);
        if (! $lock->get()) {
            throw $this->deferred(2);
        }

        try {
            $state = Cache::get($key, []);
            $now = now()->getTimestamp();
            $remaining = (int) ($state['blocked_until'] ?? 0) - $now;
            if ($remaining > 0) {
                throw $this->deferred($remaining);
            }

            try {
                $result = $telegram->call($method, $payload);
            } catch (TelegramBotApiException $exception) {
                $now = now()->getTimestamp();
                if ($exception->retryAfterSeconds !== null) {
                    $delay = $exception->retryAfterSeconds;
                    Cache::put($key, [
                        'blocked_until' => $now + $delay,
                        'failures' => 0,
                        'window_until' => 0,
                    ], $delay + self::FAILURE_WINDOW);
                } elseif ($exception->transportFailure) {
                    $wasOpen = (int) ($state['failures'] ?? 0) >= self::THRESHOLD;
                    $insideWindow = (int) ($state['window_until'] ?? 0) > $now;
                    $failures = $wasOpen ? self::THRESHOLD
                        : ($insideWindow ? (int) $state['failures'] + 1 : 1);
                    $windowUntil = $insideWindow ? (int) $state['window_until'] : $now + self::FAILURE_WINDOW;
                    Cache::put($key, [
                        'blocked_until' => $failures >= self::THRESHOLD ? $now + self::COOLDOWN : 0,
                        'failures' => $failures,
                        'window_until' => $windowUntil,
                    ], self::COOLDOWN + self::FAILURE_WINDOW);
                } elseif ($exception->notModified) {
                    Cache::forget($key);
                }

                throw $exception;
            }

            Cache::forget($key);

            return $result;
        } finally {
            $lock->release();
        }
    }

    private function deferred(int $seconds): TelegramBotApiException
    {
        return new TelegramBotApiException(
            'Telegram event publication temporarily deferred.',
            definitelyRejected: true,
            retryAfterSeconds: $seconds,
            deferred: true,
        );
    }
}
