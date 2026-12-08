<?php

namespace App\Modules\Contract\Domain\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'contract_id', 'version', 'state', 'origin', 'base_snapshot', 'snapshot',
    'reason', 'proposed_by_user_id', 'responded_by_user_id', 'responded_at', 'effective_at',
])]
final class ContractRevision extends Model
{
    public function contract(): BelongsTo
    {
        return $this->belongsTo(Contract::class);
    }

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'base_snapshot' => 'array',
            'snapshot' => 'array',
            'responded_at' => 'datetime',
            'effective_at' => 'datetime',
        ];
    }
}
