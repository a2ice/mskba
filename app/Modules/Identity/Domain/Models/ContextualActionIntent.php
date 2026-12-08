<?php

namespace App\Modules\Identity\Domain\Models;

use Illuminate\Database\Eloquent\Model;

final class ContextualActionIntent extends Model
{
    protected $guarded = ['id'];
    protected $hidden = ['browser_hash', 'payload', 'signup', 'contact_id'];

    protected function casts(): array
    {
        return [
            'payload' => 'encrypted:array', 'signup' => 'encrypted:array',
            'expires_at' => 'datetime', 'completed_at' => 'datetime', 'cancelled_at' => 'datetime',
            'created_account_at' => 'datetime', 'welcome_sent_at' => 'datetime',
        ];
    }
}
