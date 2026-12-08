<?php

namespace App\Modules\Event\Domain\Models;

use Illuminate\Database\Eloquent\Model;

final class GameHistoricalCorrection extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'base_version' => 'integer',
            'before_snapshot' => 'array',
            'proposal' => 'array',
            'after_snapshot' => 'array',
            'decided_at' => 'immutable_datetime',
        ];
    }
}
