<?php

namespace App\Modules\Identity\Domain\Models;

use Illuminate\Database\Eloquent\Model;

final class UserDuplicateVerification extends Model
{
    protected $fillable = [
        'user_duplicate_id', 'primary_user_id', 'source_user_id',
        'requested_by_user_id', 'code', 'evidence_hash', 'status',
        'attempts', 'expires_at', 'confirmed_at',
    ];

    protected $hidden = ['code'];

    protected function casts(): array
    {
        return [
            'code' => 'encrypted',
            'primary_user_id' => 'integer',
            'source_user_id' => 'integer',
            'requested_by_user_id' => 'integer',
            'attempts' => 'integer',
            'expires_at' => 'datetime',
            'confirmed_at' => 'datetime',
        ];
    }
}
