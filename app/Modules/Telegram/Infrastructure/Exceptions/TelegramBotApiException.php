<?php

namespace App\Modules\Telegram\Infrastructure\Exceptions;

use RuntimeException;

final class TelegramBotApiException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly bool $definitelyRejected = false,
        public readonly bool $notModified = false,
    ) {
        parent::__construct($message);
    }
}
