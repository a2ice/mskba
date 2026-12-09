<?php

namespace App\Modules\Invitation\Domain\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class EventInvitationLinkVisit extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['visitor_hash', 'viewer_user_id'];

    protected function casts(): array
    {
        return [
            'first_seen_at' => 'datetime', 'last_seen_at' => 'datetime',
            'started_at' => 'datetime', 'registered_at' => 'datetime', 'identified_at' => 'datetime',
            'viewer_user_id' => 'integer',
        ];
    }

    public function invitation(): BelongsTo
    {
        return $this->belongsTo(AccountInvitation::class, 'account_invitation_id');
    }
}
