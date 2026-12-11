<?php

namespace App\Modules\Telegram\Application\UseCases;

use App\Modules\Event\Domain\Models\Event;
use App\Modules\Event\Domain\Enums\EventStatusEnum;
use App\Modules\Event\Domain\Enums\EventVisibilityEnum;
use Illuminate\Support\Facades\DB;
use App\Modules\Telegram\Domain\Enums\TelegramEventPublicationMode;
use App\Modules\Telegram\Domain\Models\TelegramChat;
use App\Modules\Telegram\Domain\Models\TelegramEventPublication;
use InvalidArgumentException;

final class PrepareTelegramEventPublicationsHandler
{
    public const ACTIONS = ['refresh', 'republish', 'add_poll', 'restart_poll', 'delete'];

    /** @param array<int, int|string> $chatIds */
    public function handle(Event $event, array $chatIds, string $mode = 'card'): void
    {
        $publicationMode = TelegramEventPublicationMode::tryFrom($mode);
        if ($publicationMode === null || ($publicationMode === TelegramEventPublicationMode::CARD_WITH_POLL
            && ! app(ApplyInitialTelegramPollParticipation::class)->eligible($event))) {
            throw new InvalidArgumentException('Опрос доступен для бесплатного открытого мероприятия с подтверждённым временем, без аренды и отдельного допуска к игре.');
        }
        $chatIds = array_values(array_unique(array_map('intval', $chatIds)));
        $chats = TelegramChat::query()
            ->whereKey($chatIds)
            ->where('is_active', true)
            ->where('publishes_events', true)
            ->get(['id', 'telegram_chat_id']);
        $availableChatIds = $chats->pluck('id')->map(fn ($id): int => (int) $id)->all();

        sort($chatIds);
        sort($availableChatIds);

        if ($chatIds === [] || $chatIds !== $availableChatIds) {
            throw new InvalidArgumentException('Выберите хотя бы один доступный Telegram-чат.');
        }

        foreach ($chats as $chat) {
            TelegramEventPublication::query()->firstOrCreate(
                [
                    'event_id' => $event->id,
                    'chat_id' => (string) $chat->telegram_chat_id,
                ],
                ['status' => 'pending', 'mode' => $publicationMode],
            );
        }
    }

    /**
     * Queue at most one explicit lifecycle operation per existing publication.
     * The update handler has already checked the event management permission;
     * IDs are scoped to this event and an active registered destination.
     * All network effects remain under the existing publication worker lock.
     */
    public function queueActions(Event $event, array $actions): void
    {
        DB::transaction(function () use ($event, $actions): void {
            foreach ($actions as $id => $action) {
                if ($action === null || $action === '') {
                    continue;
                }
                if (! ctype_digit((string) $id) || ! in_array($action, self::ACTIONS, true)) {
                    throw new InvalidArgumentException('Неизвестное действие с публикацией Telegram.');
                }
                $publication = $event->telegramPublications()->whereKey((int) $id)->lockForUpdate()->first();
                if ($publication === null || ! TelegramChat::query()->where('telegram_chat_id', $publication->chat_id)
                    ->where('is_active', true)->where('publishes_events', true)->exists()) {
                    throw new InvalidArgumentException('Публикация Telegram недоступна.');
                }
                if ($publication->pending_action !== null && $publication->pending_action !== $action) {
                    throw new InvalidArgumentException('Дождитесь завершения предыдущего действия с публикацией.');
                }
                $poll = $publication->polls()->latest('generation')->first();
                if (($publication->message_id === null && $publication->send_started_at !== null)
                    || ($poll !== null && $poll->message_id === null && $poll->send_started_at !== null)) {
                    throw new InvalidArgumentException('Исход предыдущей отправки неизвестен. Требуется проверка публикации администратором.');
                }
                if ($action !== 'delete' && ($event->status !== EventStatusEnum::PUBLISHED
                    || $event->visibility !== EventVisibilityEnum::PUBLIC || ! $event->starts_at?->isFuture()
                    || $event->isClosed())) {
                    throw new InvalidArgumentException('Публиковать можно только открытое предстоящее мероприятие.');
                }
                if ($publication->status === 'removed' && $action !== 'republish') {
                    throw new InvalidArgumentException('Удалённую публикацию можно опубликовать заново.');
                }
                if (in_array($action, ['add_poll', 'restart_poll'], true)) {
                    if ($publication->message_id === null
                        || ! app(ApplyInitialTelegramPollParticipation::class)->eligible($event)
                        || ($action === 'add_poll' && $publication->mode !== TelegramEventPublicationMode::CARD)
                        || ($action === 'restart_poll' && ($publication->mode !== TelegramEventPublicationMode::CARD_WITH_POLL
                            || $poll === null || $poll->message_id === null))) {
                        throw new InvalidArgumentException('Создание нового опроса для этой публикации сейчас недоступно.');
                    }
                }
                $publication->update(['pending_action' => $action, 'last_error' => null]);
            }
        });
    }
}
