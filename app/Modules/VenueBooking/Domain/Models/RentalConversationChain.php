<?php

namespace App\Modules\VenueBooking\Domain\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['public_id', 'venue_booking_id', 'pre_request_id', 'external_claim_id', 'nodes', 'ready'])]
final class RentalConversationChain extends Model
{
    // Internal routing snapshot; never expose participant IDs by default.
    protected $hidden = ['nodes'];

    public function edges(): HasMany
    {
        return $this->hasMany(RentalConversationEdge::class, 'chain_id')->orderBy('position');
    }

    protected function casts(): array
    {
        return ['nodes' => 'array', 'ready' => 'boolean'];
    }
}
