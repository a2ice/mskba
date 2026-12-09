<?php

namespace App\Modules\Telegram\Infrastructure\Jobs;

use App\Modules\Social\Application\Exceptions\SocialActionRateLimitException;
use App\Modules\Telegram\Application\Services\TelegramPollVoterIdentity;
use App\Modules\Telegram\Application\UseCases\ApplyInitialTelegramPollParticipation;
use App\Modules\Telegram\Domain\Models\TelegramAccount;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class ProcessTelegramPollParticipationJob implements ShouldQueue, ShouldBeUniqueUntilProcessing
{
    use Queueable;

    public int $tries = 3;

    public int $uniqueFor = 300;

    public function __construct(public readonly int $eventId, public readonly int $telegramUserId)
    {
        $this->onConnection((string) config('telegram.queue_connection', 'redis'));
        $this->onQueue((string) config('telegram.queues.background', 'telegram-background'));
    }

    public function uniqueId(): string
    {
        return $this->eventId.':'.$this->telegramUserId;
    }

    public function handle(TelegramPollVoterIdentity $identity, ApplyInitialTelegramPollParticipation $writer): void
    {
        $resolved = $identity->resolve(TelegramAccount::query()->where('telegram_user_id', $this->telegramUserId)->first());
        if ($resolved['state'] !== 'linked') {
            return;
        }
        try {
            $writer->handle($this->eventId, (int) $resolved['user']->id);
        } catch (SocialActionRateLimitException $exception) {
            $this->release($exception->retryAfter);
        } catch (InvalidArgumentException) {
            // Expected domain rejection (capacity, reconfirmation): keep vote only.
        } catch (HttpExceptionInterface $exception) {
            if (! in_array($exception->getStatusCode(), [403, 409, 422], true)) {
                throw $exception;
            }
        }
    }
}
