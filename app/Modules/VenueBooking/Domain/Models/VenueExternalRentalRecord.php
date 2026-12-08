<?php

namespace App\Modules\VenueBooking\Domain\Models;

use App\Modules\Identity\Domain\Models\User;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'venue_booking_id', 'record_key', 'creation_hash', 'renter_kind',
    'renter_user_id', 'renter_label', 'internal_note', 'agreed_amount_minor', 'currency',
])]
final class VenueExternalRentalRecord extends Model
{
    // Private information must be explicitly projected by the authorized service.
    protected $hidden = [
        'venue_booking_id', 'creation_hash', 'renter_kind', 'renter_user_id',
        'renter_label', 'internal_note', 'agreed_amount_minor', 'currency',
        'renter', 'booking',
    ];

    public function booking(): BelongsTo
    {
        return $this->belongsTo(VenueBooking::class, 'venue_booking_id');
    }

    public function renter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'renter_user_id');
    }

    protected function casts(): array
    {
        return ['renter_user_id' => 'integer', 'agreed_amount_minor' => 'integer'];
    }
}
