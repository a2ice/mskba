<?php

namespace App\Modules\Invitation\Domain\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class EventInvitationLink extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['token_hash', 'token_ciphertext'];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
            'token_ciphertext' => 'encrypted',
        ];
    }

    public function isActive(): bool
    {
        return $this->revoked_at === null && ($this->expires_at === null || $this->expires_at->isFuture());
    }

    public function visits(): HasMany
    {
        return $this->hasMany(EventInvitationLinkVisit::class);
    }

    public function invitations(): HasMany
    {
        return $this->hasMany(AccountInvitation::class, 'event_invitation_link_id');
    }
}
