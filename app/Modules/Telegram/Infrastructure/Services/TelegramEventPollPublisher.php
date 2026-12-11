<?php

namespace App\Modules\Telegram\Infrastructure\Services;

use App\Modules\Event\Domain\Enums\EventStatusEnum;
use App\Modules\Event\Domain\Enums\EventVisibilityEnum;
use App\Modules\Telegram\Application\Services\TelegramEventPollTerms;
use App\Modules\Telegram\Application\UseCases\ApplyInitialTelegramPollParticipation;
use App\Modules\Telegram\Domain\Enums\TelegramEventPublicationMode;
use App\Modules\Telegram\Domain\Models\TelegramEventPoll;
use App\Modules\Telegram\Domain\Models\TelegramEventPublication;
use App\Modules\Telegram\Infrastructure\Exceptions\TelegramBotApiException;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Native poll delivery. publish() acquires the row lock; publishLocked() and
 * closeLocked() are used by the existing publication job under that lock.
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

    /** Close without creating a replacement generation. Caller owns the publication lock. */
    public function closeLocked(TelegramEventPublication $publication, TelegramBotApiClient $telegram): void
    {
        $poll = $publication->polls()->latest('generation')->first();
        if ($poll === null || $poll->status === 'closed') {
            return;
        }
        // Uncertain sends with no IDs require operator reconciliation.
        if ($poll->message_id === null) {
            if ($poll->send_started_at === null) {
                $poll->update(['status' => 'closed', 'closed_at' => now()]);
            }

            return;
        }
        $botId = explode(':', (string) config('telegram.bot_token'), 2)[0];
        if ($poll->bot_id !== $botId) {
            throw new TelegramBotApiException('Telegram poll belongs to another bot.', definitelyRejected: true);
        }
        $poll->update(['status' => 'closing', 'closed_at' => $poll->closed_at ?? now()]);
        try {
            app(TelegramEventPublicationTransport::class)->call($telegram, 'stopPoll', [
                'chat_id' => $publication->chat_id, 'message_id' => $poll->message_id,
            ]);
        } catch (TelegramBotApiException $exception) {
            if (! $exception->definitelyRejected || (! str_contains($exception->getMessage(), 'poll has already been closed')
                && ! str_contains($exception->getMessage(), 'message to stop not found'))) {
                throw $exception;
            }
        }
        $poll->update(['status' => 'closed', 'last_error' => null]);
    }

    /** Caller holds the publication row cache lock. */
    public function publishLocked(int $publicationId, TelegramBotApiClient $telegram): ?TelegramEventPoll
    {
        $publication = TelegramEventPublication::query()->with('event')->find($publicationId);
        $event = $publication?->event;

        if ($publication === null || $event === null
            || $publication->mode !== TelegramEventPublicationMode::CARD_WITH_POLL
            || in_array($publication->pending_action, ['delete', 'republish', 'restart_poll'], true)
            || $publication->message_id === null || $publication->status !== 'published'
            || $event->visibility !== EventVisibilityEnum::PUBLIC
            || $event->status !== EventStatusEnum::PUBLISHED
            || ! app(ApplyInitialTelegramPollParticipation::class)->eligible($event)) {
            return null;
        }

        $botId = explode(':', (string) config('telegram.bot_token'), 2)[0];
        if (preg_match('/\A[1-9][0-9]*\z/', $botId) !== 1) {
            throw new TelegramBotApiException('Telegram bot identity is invalid.', definitelyRejected: true);
        }

        // A new generation is created only by the explicit lifecycle action.
        $poll = $publication->polls()->latest('generation')->first()
            ?? $publication->polls()->firstOrCreate(['generation' => 1], ['bot_id' => $botId]);
        if ($poll->bot_id !== $botId) {
            throw new TelegramBotApiException('Telegram poll belongs to another bot.', definitelyRejected: true);
        }

        if ($poll->poll_id !== null || in_array($poll->status, ['closing', 'closed'], true)) {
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
