<?php

namespace App\Modules\Telegram\Application\UseCases;

use App\Modules\Event\Domain\Enums\EventStatusEnum;
use App\Modules\Event\Domain\Enums\EventVisibilityEnum;
use App\Modules\Telegram\Domain\Enums\TelegramEventPublicationMode;
use App\Modules\Telegram\Domain\Models\TelegramEventPoll;
use App\Modules\Telegram\Infrastructure\Services\TelegramStagingGuard;
use App\Modules\Telegram\Infrastructure\Jobs\ProcessTelegramPollParticipationJob;
use Illuminate\Support\Facades\DB;

/**
 * Durable ingress. The separate background writer rechecks current participation rules.
 */
final class RecordTelegramPollAnswer
{
    /** @param array<string, mixed> $answer */
    public function handle(array $answer, int $updateId): void
    {
        $pollId = $answer['poll_id'] ?? null;
        $voterId = data_get($answer, 'user.id');
        $options = $answer['option_ids'] ?? null;
        $botId = explode(':', (string) config('telegram.bot_token'), 2)[0];

        if ($updateId <= 0 || preg_match('/\A[1-9][0-9]*\z/', $botId) !== 1
            || ! is_string($pollId) || $pollId === '' || strlen($pollId) > 128
            || ! is_int($voterId) || $voterId <= 0
            || data_get($answer, 'user.is_bot') !== false
            || array_key_exists('voter_chat', $answer)
            || ! is_array($options) || ! array_is_list($options)
            || count($options) > 1
            || ($options !== [] && ! in_array($options[0], [0, 1, 2], true))) {
            return;
        }

        $eventId = DB::transaction(function () use ($pollId, $botId, $voterId, $options, $updateId): ?int {
            $poll = TelegramEventPoll::query()
                ->where('poll_id', $pollId)->where('bot_id', $botId)
                ->lockForUpdate()->first();
            if ($poll === null && TelegramStagingGuard::mayRetryEarlyPoll($botId, $voterId)) {
                // Telegram may deliver the first vote while sendPoll is in flight.
                // Do not acknowledge it yet; webhook retries (or polling offset) preserve it.
                abort(503, 'Poll registration in progress.');
            }
            $publication = $poll?->publication;
            $event = $publication?->event;

            if ($poll === null || $poll->status !== 'open' || $poll->closed_at !== null
                || $publication === null || $publication->mode !== TelegramEventPublicationMode::CARD_WITH_POLL
                || in_array($publication->pending_action, ['delete', 'republish', 'restart_poll'], true)
                || $event === null || $event->visibility !== EventVisibilityEnum::PUBLIC
                || $event->status !== EventStatusEnum::PUBLISHED
                || ($event->getAttributes()['closed_at'] ?? null) !== null
                || ($poll->terms_hash !== null && ($event->starts_at === null || ! $event->starts_at->isFuture()))
                || ! TelegramStagingGuard::allowsPollTarget($publication->chat_id, $voterId)) {
                return null;
            }

            // Telegram can choose a fresh random update_id after a week without
            // updates. Receipts may be delayed by up to 24h. A sufficiently long
            // poll-local idle gap separates live sequences without comparing IDs
            // from different epochs. Not intended for arbitrary historical replay.
            $now = now();
            $epoch = $poll->vote_epoch;
            if ($poll->last_vote_received_at !== null
                && $poll->last_vote_received_at->lessThanOrEqualTo($now->copy()->subDays(6))) {
                $epoch++;
            }

            $inserted = DB::table('telegram_event_poll_receipts')->insertOrIgnore([
                'event_poll_id' => $poll->id,
                'epoch' => $epoch,
                'update_id' => $updateId,
                'telegram_user_id' => $voterId,
                'option_index' => $options[0] ?? null,
                'received_at' => $now,
            ]);

            if ($inserted === 0) {
                return $poll->terms_hash === null ? null : (int) $event->id;
            }

            $poll->update(['vote_epoch' => $epoch, 'last_vote_received_at' => $now]);

            $key = ['event_poll_id' => $poll->id, 'telegram_user_id' => $voterId];
            $previous = DB::table('telegram_event_poll_votes')->where($key)->first();

            if ($previous !== null && ((int) $previous->epoch > $epoch
                || ((int) $previous->epoch === $epoch && (int) $previous->update_id >= $updateId))) {
                return null;
            }

            DB::table('telegram_event_poll_votes')->updateOrInsert($key, [
                'epoch' => $epoch,
                'update_id' => $updateId,
                'option_index' => $options[0] ?? null,
                'received_at' => $now,
            ]);

            return $poll->terms_hash === null ? null : (int) $event->id;
        }, 3);

        if ($eventId !== null) {
            ProcessTelegramPollParticipationJob::dispatch($eventId, $voterId)->afterCommit();
        }
    }
}
