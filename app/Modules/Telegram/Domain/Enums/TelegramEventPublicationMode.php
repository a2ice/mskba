<?php

namespace App\Modules\Telegram\Domain\Enums;

enum TelegramEventPublicationMode: string
{
    case CARD = 'card';
    case CARD_WITH_POLL = 'card_with_poll';
}
