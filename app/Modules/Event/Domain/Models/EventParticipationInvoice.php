<?php

namespace App\Modules\Event\Domain\Models;

use App\Modules\Event\Domain\Enums\EventParticipationInvoiceStatusEnum;
use App\Modules\Identity\Domain\Models\User;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'public_id', 'event_id', 'payer_user_id', 'issued_by_actor_id', 'settled_by_actor_id',
    'status', 'currency', 'amount_minor', 'event_title', 'terms_snapshot', 'settlement_basis',
    'settlement_note', 'issued_at', 'settled_at',
])]
final class EventParticipationInvoice extends Model
{
    public function payer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'payer_user_id')->withTrashed();
    }

    protected function casts(): array
    {
        return [
            'status' => EventParticipationInvoiceStatusEnum::class,
            'amount_minor' => 'integer',
            'terms_snapshot' => 'array',
            'issued_at' => 'immutable_datetime',
            'settled_at' => 'immutable_datetime',
        ];
    }
}
