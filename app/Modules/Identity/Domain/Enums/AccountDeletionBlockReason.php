<?php

namespace App\Modules\Identity\Domain\Enums;

enum AccountDeletionBlockReason: string
{
    case WALLET_BALANCE = 'wallet_balance';
    case ACTIVE_RENTAL_PRE_REQUEST = 'active_rental_pre_request';
    case ACTIVE_RENTAL = 'active_rental';
    case RENTAL_PAYMENT_COMMITMENT = 'rental_payment_commitment';
    case ACTIVE_RENTAL_COORDINATION = 'active_rental_coordination';
    case ACTIVE_EVENT_ORGANIZER = 'active_event_organizer';
    case VENUE_OWNER = 'venue_owner';
    case SOLE_ENTITY_OWNER = 'sole_entity_owner';
    case ACCOUNT_CHANGED = 'account_changed';
    case CONTACTS_CHANGED = 'contacts_changed';
    case OTHER = 'other';
}
