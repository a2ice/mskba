<?php

namespace App\Modules\VenueBooking\Domain\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['public_id', 'claim_id', 'uploaded_by_actor_id', 'path', 'name', 'mime', 'size', 'message_id', 'client_id', 'content_hash', 'evidence_by_actor_id', 'evidence_at'])]
final class VenueExternalRentalClaimFile extends Model
{
    protected $hidden = ['path', 'uploaded_by_actor_id', 'claim_id', 'client_id', 'content_hash', 'evidence_by_actor_id'];
}
