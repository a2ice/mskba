<?php

namespace App\Modules\Telegram\Infrastructure\Services;

use App\Modules\Event\Domain\Enums\EventStatusEnum;
use App\Modules\Event\Domain\Enums\EventVisibilityEnum;
use App\Modules\Telegram\Application\Services\TelegramEventPollTerms;
use App\Modules\Telegram\Domain\Enums\TelegramEventPublicationMode;
use App\Modules\Telegram\Domain\Models\TelegramEventPoll;
use App\Modules\Telegram\Domain\Models\TelegramEventPublication;
use App\Modules\Telegram\Infrastructure\Exceptions\TelegramBotApiException;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Foundation only: no dispatcher calls this service until receipt handling and
 * lifecycle rules are implemented. The caller must not already hold the row lock.
 */
final class TelegramEventPollPublisher
{
    public const OPTIONS = ['Пойду', 'Не пойду', 'Подумаю'];

    public function publish(int $publicationId, TelegramBotApiClient $telegram): ?TelegramEventPoll
    {
        if (! $telegram->isConfigured()) {
            return null;
        }

        return Cache::lock("telegram:event-publication:row:{$publicationId}", 120)
            ->block(5, fn () => $this->publishLocked($publicationId, $telegram));
    }

    private function publishLocked(int $publicationId, TelegramBotApiClient $telegram): ?TelegramEventPoll
    {
        $publication = TelegramEventPublication::query()->with('event')->find($publicationId);
        $event = $publication?->event;

        if ($publication === null || $event === null
            || $publication->mode !== TelegramEventPublicationMode::CARD_WITH_POLL
            || $publication->message_id === null || $publication->status !== 'published'
            || $event->visibility !== EventVisibilityEnum::PUBLIC
            || $event->status !== EventStatusEnum::PUBLISHED
            || $event->starts_at === null || ! $event->starts_at->isFuture()) {
            return null;
        }

        $botId = explode(':', (string) config('telegram.bot_token'), 2)[0];
        if (preg_match('/\A[1-9][0-9]*\z/', $botId) !== 1) {
            throw new TelegramBotApiException('Telegram bot identity is invalid.', definitelyRejected: true);
        }

        // Generation 1 only: later lifecycle work must explicitly authorize replacement.
        $poll = $publication->polls()->firstOrCreate(['generation' => 1], ['bot_id' => $botId]);
        if ($poll->bot_id !== $botId) {
            throw new TelegramBotApiException('Telegram poll belongs to another bot.', definitelyRejected: true);
        }

        if ($poll->poll_id !== null || $poll->status === 'closed') {
            return $poll;
        }
        if ($poll->send_started_at !== null) {
            $poll->update([
                'status' => 'unknown',
                'last_error' => 'Telegram poll send outcome unknown; manual reconciliation required.',
            ]);

            return $poll;
        }

        $poll->update([
            'send_started_at' => now(), 'status' => 'sending', 'last_error' => null,
            'terms_hash' => TelegramEventPollTerms::hash($event),
        ]);

        try {
            $response = app(TelegramEventPublicationTransport::class)->call($telegram, 'sendPoll', [
                'chat_id' => $publication->chat_id,
                'question' => 'Планируете участвовать? Голос виден участникам чата. Фактическое участие определяется на MSKBA.',
                'options' => array_map(static fn (string $text): array => ['text' => $text], self::OPTIONS),
                'is_anonymous' => false,
                'type' => 'regular',
                'allows_multiple_answers' => false,
                'allows_revoting' => true,
                'shuffle_options' => false,
                'allow_adding_options' => false,
                'reply_parameters' => [
                    'message_id' => $publication->message_id,
                    'allow_sending_without_reply' => false,
                ],
            ]);

            $pollId = data_get($response, 'result.poll.id');
            $messageId = data_get($response, 'result.message_id');

            if (! is_string($pollId) || $pollId === '' || strlen($pollId) > 128
                || ! is_int($messageId) || $messageId <= 0) {
                throw new TelegramBotApiException('Telegram did not return valid poll and message identifiers.');
            }

            $poll->update([
                'poll_id' => $pollId,
                'message_id' => $messageId,
                'status' => 'open',
                'send_started_at' => null,
                'published_at' => now(),
                'last_error' => null,
            ]);

            return $poll;
        } catch (Throwable $exception) {
            $poll->refresh();
            $rejected = $exception instanceof TelegramBotApiException && $exception->definitelyRejected;
            $deferred = $rejected && $exception->deferred;
            $poll->update([
                'status' => $deferred ? 'pending' : ($rejected ? 'failed' : 'unknown'),
                'send_started_at' => $rejected ? null : $poll->send_started_at,
                'last_error' => $deferred ? null : ($rejected
                    ? mb_substr($exception->getMessage(), 0, 1000)
                    : 'Telegram poll send outcome unknown; manual reconciliation required.'),
            ]);

            throw $exception;
        }
    }
}
