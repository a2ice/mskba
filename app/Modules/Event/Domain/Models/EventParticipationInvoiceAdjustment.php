<?php

namespace App\Modules\Event\Domain\Models;

use App\Modules\Identity\Domain\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class EventParticipationInvoiceAdjustment extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'delta_minor' => 'integer', 'target_minor' => 'integer',
            'calculation_snapshot' => 'array',
            'issued_at' => 'immutable_datetime', 'settled_at' => 'immutable_datetime',
        ];
    }

    public function payer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'payer_user_id')->withTrashed();
    }
}
