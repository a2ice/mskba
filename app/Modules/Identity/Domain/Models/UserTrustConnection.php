<?php

namespace App\Modules\Identity\Domain\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Directed personal trust storage only. Not an authorization rule.
 * Future mutations must use a transactional, canonical-identity-aware handler.
 */
#[Fillable(['owner_user_id', 'trusted_user_id', 'removed_at'])]
final class UserTrustConnection extends Model
{
    protected function casts(): array
    {
        return ['removed_at' => 'immutable_datetime'];
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }

    public function trustedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'trusted_user_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(UserTrustConnectionEvent::class, 'connection_id');
    }
}
