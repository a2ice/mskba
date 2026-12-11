<?php

namespace App\Modules\Telegram\Infrastructure\Jobs;

use App\Modules\Event\Domain\Enums\EventStatusEnum;
use App\Modules\Event\Domain\Enums\EventVisibilityEnum;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Telegram\Application\Services\TelegramEventMessageBuilder;
use App\Modules\Telegram\Application\Services\TelegramEventPollTerms;
use App\Modules\Telegram\Application\UseCases\ApplyInitialTelegramPollParticipation;
use App\Modules\Telegram\Domain\Enums\TelegramEventPublicationMode;
use App\Modules\Telegram\Infrastructure\Services\TelegramEventPollPublisher;
use App\Modules\Telegram\Domain\Models\TelegramEventPublication;
use App\Modules\Telegram\Infrastructure\Exceptions\TelegramBotApiException;
use App\Modules\Telegram\Infrastructure\Services\TelegramBotApiClient;
use App\Modules\Telegram\Infrastructure\Services\TelegramEventPublicationTransport;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

final class SyncTelegramEventPublicationJob implements ShouldQueue, ShouldBeUniqueUntilProcessing
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 75;

    public int $maxExceptions = 3;

    public ?int $retryDeadline = null;

    // Default property preserves compatibility with previously serialized event-level jobs.
    public ?int $publicationId = null;

    /** @var list<int> */
    public array $backoff = [10, 30, 90];

    public function __construct(
        public readonly int $eventId,
        public readonly string $syncKey = 'change',
        ?int $publicationId = null,
    ) {
        $this->publicationId = $publicationId;
        $this->retryDeadline = $publicationId === null ? null : now()->addHour()->getTimestamp();
        $this->onConnection((string) config('telegram.queue_connection', 'redis'));
        $this->onQueue((string) config('telegram.queues.background', 'telegram-background'));
    }

    public function retryUntil(): ?int
    {
        return $this->retryDeadline;
    }

    public function uniqueId(): string
    {
        return $this->publicationId === null
            ? $this->eventId.':'.$this->syncKey
            : 'publication:'.$this->publicationId;
    }

    public function uniqueFor(): int
    {
        if ($this->publicationId === null && str_starts_with($this->syncKey, 'start:')) {
            $scheduledAt = (int) substr($this->syncKey, strlen('start:'));

            if ($scheduledAt > 0) {
                return max(300, $scheduledAt - now()->getTimestamp() + 3600);
            }
        }

        return 300;
    }

    public function handle(
        TelegramBotApiClient $telegram,
        TelegramEventMessageBuilder $messages,
    ): void {
        if (! $telegram->isConfigured()) {
            return;
        }

        if ($this->publicationId === null) {
            // The aggregate job only fans out. Each child has its own retry budget
            // and loads the latest event state when it actually runs.
            // A bounded coalescing window starts with the first queued change.
            // Pending children share the publication key; the worker reads fresh
            // state and releases uniqueness before processing, so a change during
            // a network call can enqueue a follow-up. Scheduled refreshes do not
            // introduce an additional delay.
            $delay = str_starts_with($this->syncKey, 'start:')
                ? 0
                : max(0, min(10, (int) config('telegram.event_publication.coalesce_seconds', 3)));

            TelegramEventPublication::query()
                ->where('event_id', $this->eventId)
                ->select('id')
                ->chunkById(100, function ($publications) use ($delay): void {
                    foreach ($publications as $publication) {
                        $dispatch = self::dispatch($this->eventId, 'change', (int) $publication->id)
                            ->afterCommit();

                        if ($delay > 0) {
                            $dispatch->delay($delay);
                        }
                    }
                });

            return;
        }

        try {
            Cache::lock("telegram:event-publication:row:{$this->publicationId}", 120)
                ->block(5, fn () => $this->sync($telegram, $messages));
        } catch (TelegramBotApiException $exception) {
            if ($exception->retryAfterSeconds === null) {
                throw $exception;
            }

            // Release the worker immediately; never sleep for a remote cooldown.
            $this->release($exception->retryAfterSeconds);
        }
    }

    private function sync(
        TelegramBotApiClient $telegram,
        TelegramEventMessageBuilder $messages,
    ): void {
        $event = Event::query()->withTrashed()
            ->with([
                'venue.schedule',
                'court',
                'sourceBooking',
                'booking',
                'participants.user.profile',
                'primaryGame' => fn ($query) => $query->with([
                    'sides.team',
                    'admissions.user',
                    'admissions.team',
                    'rosterEntries',
                ]),
                'games' => fn ($query) => $query
                    ->with('sides')
                    ->orderByRaw('scheduled_starts_at nulls last')
                    ->orderBy('id'),
            ])
            ->find($this->eventId);

        if ($event === null) {
            return;
        }

        $publication = TelegramEventPublication::query()
            ->where('event_id', $this->eventId)
            ->find($this->publicationId);

        if ($publication === null) {
            return;
        }

        $isPublic = ! $event->trashed() && $event->visibility === EventVisibilityEnum::PUBLIC;
        $isVisible = $isPublic && $event->status !== EventStatusEnum::DRAFT;
        $canCreate = $event->status === EventStatusEnum::PUBLISHED
            && $event->starts_at?->isFuture()
            && $isPublic;

        $polls = app(TelegramEventPollPublisher::class);
        if ($publication->pending_action !== null) {
            $this->applyPublicationAction($publication, $event, $polls, $telegram, $canCreate && ! $event->isClosed());
        }
        if ($publication->status === 'removed' || $publication->pending_action !== null) {
            return;
        }
        $pollEligible = $publication->mode === TelegramEventPublicationMode::CARD_WITH_POLL
            && $isVisible && app(ApplyInitialTelegramPollParticipation::class)->eligible($event);
        $poll = $publication->mode === TelegramEventPublicationMode::CARD_WITH_POLL
            ? $publication->polls()->latest('generation')->first() : null;
        if ($poll !== null && (! $pollEligible || ($poll->send_started_at !== null || $poll->message_id !== null)
            && $poll->terms_hash !== TelegramEventPollTerms::hash($event))) {
            // Make stale poll non-actionable locally before attempting remote closure.
            $polls->closeLocked($publication, $telegram);
        }

        $this->syncPublication(
            $telegram,
            $messages,
            $event,
            $publication,
            $isVisible,
            $canCreate,
        );

        if ($pollEligible) {
            $polls->publishLocked($publication->id, $telegram);
        }
    }

    /** Called under the same cache lock as normal card/poll delivery. */
    private function applyPublicationAction(
        TelegramEventPublication $publication,
        Event $event,
        TelegramEventPollPublisher $polls,
        TelegramBotApiClient $telegram,
        bool $canCreate,
    ): void {
        $action = $publication->pending_action;
        $poll = $publication->polls()->latest('generation')->first();
        if (($publication->message_id === null && $publication->send_started_at !== null)
            || ($poll !== null && $poll->message_id === null && $poll->send_started_at !== null)) {
            $publication->update(['last_error' => 'Telegram send outcome unknown; manual reconciliation required.']);

            return;
        }

        $eligible = app(ApplyInitialTelegramPollParticipation::class)->eligible($event);
        if ($action !== 'delete' && (! $canCreate || (in_array($action, ['add_poll', 'restart_poll'], true) && ! $eligible))) {
            $publication->update(['pending_action' => null, 'last_error' => 'Event conditions no longer permit the requested publication action.']);

            return;
        }

        try {
            if ($action === 'refresh') {
                $publication->update(['content_hash' => null, 'last_error' => null, 'pending_action' => null]);

                return;
            }

            if (in_array($action, ['delete', 'republish', 'restart_poll'], true)) {
                $polls->closeLocked($publication, $telegram);
                $poll?->refresh();
            }

            if (in_array($action, ['delete', 'republish'], true)) {
                // A delete can be retried after a crash. A missing message is
                // already deleted; a permission/age rejection is not success.
                if ($poll?->message_id !== null) {
                    $this->deleteMessage($telegram, $publication, $poll->message_id);
                }
                if ($publication->message_id !== null) {
                    $this->deleteMessage($telegram, $publication, $publication->message_id);
                }
            }

            // Commit the replacement generation and consume the command
            // together BEFORE a new send. Retries reuse normal durable send markers.
            DB::transaction(function () use ($publication, $poll, $action, $eligible): void {
                $attributes = ['pending_action' => null, 'last_error' => null, 'content_hash' => null];
                if ($action === 'add_poll') {
                    $attributes['mode'] = TelegramEventPublicationMode::CARD_WITH_POLL;
                }
                if (in_array($action, ['delete', 'republish'], true)) {
                    $attributes += [
                        'message_id' => null, 'send_started_at' => null,
                        'status' => $action === 'delete' ? 'removed' : 'pending',
                        'synced_at' => now(),
                    ];
                }
                if ($action === 'restart_poll'
                    || ($action === 'republish' && $eligible && $publication->mode === TelegramEventPublicationMode::CARD_WITH_POLL)) {
                    if ($poll !== null) {
                        $publication->polls()->firstOrCreate(
                            ['generation' => $poll->generation + 1],
                            ['bot_id' => $poll->bot_id],
                        );
                    }
                }
                $publication->update($attributes);
            });
        } catch (TelegramBotApiException $exception) {
            if (! $exception->deferred) {
                $publication->update(['last_error' => mb_substr($exception->getMessage(), 0, 1000)]);
            }

            throw $exception;
        }
    }

    private function deleteMessage(
        TelegramBotApiClient $telegram,
        TelegramEventPublication $publication,
        int $messageId,
    ): void {
        try {
            app(TelegramEventPublicationTransport::class)->call($telegram, 'deleteMessage', [
                'chat_id' => $publication->chat_id, 'message_id' => $messageId,
            ]);
        } catch (TelegramBotApiException $exception) {
            if (! $exception->definitelyRejected || ! str_contains($exception->getMessage(), 'message to delete not found')) {
                throw $exception;
            }
        }
    }

    private function syncPublication(
        TelegramBotApiClient $telegram,
        TelegramEventMessageBuilder $messages,
        Event $event,
        TelegramEventPublication $publication,
        bool $isVisible,
        bool $canCreate,
    ): void {
        // A crash or transport failure after a send may mean Telegram accepted it.
        // Never create another message until an operator reconciles the first attempt.
        if ($publication->message_id === null && $publication->send_started_at !== null) {
            if ($publication->status !== 'failed') {
                $publication->forceFill([
                    'status' => 'failed',
                    'last_error' => 'Telegram send outcome unknown; manual reconciliation required.',
                    'synced_at' => now(),
                ])->save();
            }

            return;
        }

        $transport = app(TelegramEventPublicationTransport::class);

        if (! $isVisible) {
            if ($publication->message_id !== null) {
                $transport->call($telegram, 'deleteMessage', [
                    'chat_id' => $publication->chat_id,
                    'message_id' => $publication->message_id,
                ]);
            }

            $publication->forceFill([
                'message_id' => null,
                'content_hash' => null,
                'send_started_at' => null,
                'status' => 'closed',
                'last_error' => null,
                'synced_at' => now(),
            ])->save();

            return;
        }

        if ($publication->message_id === null && ! $canCreate) {
            $publication->forceFill([
                'status' => 'closed',
                'last_error' => null,
                'synced_at' => now(),
            ])->save();

            return;
        }

        $payload = [
            'chat_id' => $publication->chat_id,
            'text' => $messages->text($event, $publication->mode === TelegramEventPublicationMode::CARD_WITH_POLL),
            'parse_mode' => 'HTML',
            'disable_web_page_preview' => true,
            'reply_markup' => $messages->replyMarkup($event),
        ];
        $hash = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
        $status = $canCreate ? 'published' : 'closed';
        $creating = $publication->message_id === null;

        if (! $creating && $publication->content_hash === $hash
            && $publication->last_error === null && $publication->status !== 'failed') {
            if ($publication->status !== $status) {
                $publication->forceFill(['status' => $status, 'synced_at' => now()])->save();
            }

            return;
        }

        try {
            if ($creating) {
                // Commit the attempt marker before the external side effect.
                $publication->forceFill(['send_started_at' => now()])->save();
                $response = $transport->call($telegram, 'sendMessage', $payload);
                $messageId = data_get($response, 'result.message_id');

                if (! is_int($messageId)) {
                    throw new TelegramBotApiException('Telegram did not return message_id.');
                }

                $publication->forceFill([
                    'message_id' => $messageId,
                    'published_at' => now(),
                ]);
            } else {
                try {
                    $transport->call($telegram, 'editMessageText', [
                        ...$payload,
                        'message_id' => $publication->message_id,
                    ]);
                } catch (TelegramBotApiException $exception) {
                    if (! $exception->notModified) {
                        throw $exception;
                    }
                    // Old rows may lack a hash even though the remote text matches.
                }
            }

            $publication->forceFill([
                'status' => $status,
                'content_hash' => $hash,
                'send_started_at' => null,
                'last_error' => null,
                'synced_at' => now(),
            ])->save();
        } catch (Throwable $exception) {
            // Discard any unsaved message ID if persisting the result failed.
            $publication->refresh();

            if ($exception instanceof TelegramBotApiException && $exception->deferred) {
                // No network call occurred. The current attempt marker can be cleared.
                if ($creating) {
                    $publication->forceFill(['send_started_at' => null])->save();
                }

                throw $exception;
            }

            $definiteRejection = $exception instanceof TelegramBotApiException
                && $exception->definitelyRejected;
            $unknownSend = $creating && ! $definiteRejection;
            $publication->forceFill([
                'status' => 'failed',
                'send_started_at' => $unknownSend ? $publication->send_started_at : null,
                'last_error' => $unknownSend
                    ? 'Telegram send outcome unknown; manual reconciliation required.'
                    : mb_substr($exception->getMessage(), 0, 1000),
                'synced_at' => now(),
            ])->save();

            throw $exception;
        }
    }
}
