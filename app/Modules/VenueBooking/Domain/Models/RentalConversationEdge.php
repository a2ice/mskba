<?php

namespace App\Modules\VenueBooking\Domain\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['public_id', 'chain_id', 'position', 'from_role', 'to_role'])]
final class RentalConversationEdge extends Model
{
    public function chain(): BelongsTo
    {
        return $this->belongsTo(RentalConversationChain::class, 'chain_id');
    }

    public function getRouteKeyName(): string
    {
        return 'public_id';
    }
}
