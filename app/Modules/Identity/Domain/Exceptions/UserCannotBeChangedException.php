<?php

namespace App\Modules\Identity\Domain\Exceptions;

use App\Modules\Identity\Domain\Enums\AccountDeletionBlockReason;
use Exception;

final class UserCannotBeChangedException extends Exception
{
    public function __construct(
        string $message = 'Пользователь не может быть изменен',
        int $code = 403,
        public readonly ?AccountDeletionBlockReason $deletionReason = null,
    )
    {
        parent::__construct($message, $code);
    }
}
