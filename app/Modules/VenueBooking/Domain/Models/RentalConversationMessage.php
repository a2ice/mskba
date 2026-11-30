<?php

namespace App\Modules\VenueBooking\Domain\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use LogicException;

#[Fillable(['public_id', 'edge_id', 'author_actor_id', 'client_id', 'body'])]
final class RentalConversationMessage extends Model
{
    public const UPDATED_AT = null;

    protected static function booted(): void
    {
        static::updating(static fn () => throw new LogicException('Rental messages are immutable.'));
        static::deleting(static fn () => throw new LogicException('Rental messages are immutable.'));
    }
}
