<?php

namespace App\Modules\VenueBooking\Domain\Models;

use App\Modules\Event\Domain\Enums\VenueBookingScopeEnum;
use App\Modules\Venue\Domain\Models\Venue;
use App\Modules\Venue\Domain\Models\VenueCourt;
use App\Modules\VenueBooking\Domain\Enums\ExternalRentalClaimStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable(['public_id', 'venue_id', 'venue_court_id', 'requester_user_id', 'created_by_actor_id',
    'idempotency_key', 'payload_hash', 'scope', 'starts_at', 'ends_at', 'status', 'channel', 'comment',
    'external_rental_record_id', 'planned_event_id', 'planned_event_context', 'reviewed_by_actor_id', 'reviewed_at', 'review_reason', 'version'])]
final class VenueExternalRentalClaim extends Model
{
    protected $hidden = ['requester_user_id', 'created_by_actor_id', 'idempotency_key', 'payload_hash',
        'channel', 'comment', 'review_reason', 'reviewed_by_actor_id', 'planned_event_id', 'planned_event_context', 'source_id', 'source_snapshot_id', 'source_check_state', 'files', 'chain', 'plannedEvent'];

    public function getRouteKeyName(): string { return 'public_id'; }
    public function venue(): BelongsTo { return $this->belongsTo(Venue::class)->withTrashed(); }
    public function court(): BelongsTo { return $this->belongsTo(VenueCourt::class, 'venue_court_id')->withTrashed(); }
    public function plannedEvent(): BelongsTo { return $this->belongsTo(\App\Modules\Event\Domain\Models\Event::class, 'planned_event_id'); }
    public function record(): BelongsTo { return $this->belongsTo(VenueExternalRentalRecord::class, 'external_rental_record_id'); }
    public function chain(): HasOne { return $this->hasOne(RentalConversationChain::class, 'external_claim_id'); }
    public function files(): HasMany { return $this->hasMany(VenueExternalRentalClaimFile::class, 'claim_id'); }

    protected function casts(): array
    {
        return ['venue_id' => 'integer', 'venue_court_id' => 'integer', 'requester_user_id' => 'integer',
            'scope' => VenueBookingScopeEnum::class, 'status' => ExternalRentalClaimStatus::class,
            'starts_at' => 'immutable_datetime', 'ends_at' => 'immutable_datetime',
            'reviewed_at' => 'immutable_datetime', 'version' => 'integer', 'planned_event_context' => 'array'];
    }
}
