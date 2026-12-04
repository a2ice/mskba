<?php

namespace App\Modules\Identity\Domain\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Provenance ledger for a single directed connection, not an invitation state. */
#[Fillable(['connection_id', 'actor_user_id', 'action', 'event_key', 'source_type', 'source_id', 'reason', 'occurred_at'])]
final class UserTrustConnectionEvent extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return ['source_id' => 'integer', 'occurred_at' => 'immutable_datetime'];
    }

    public function connection(): BelongsTo
    {
        return $this->belongsTo(UserTrustConnection::class, 'connection_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }
}
