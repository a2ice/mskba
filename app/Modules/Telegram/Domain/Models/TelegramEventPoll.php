<?php

namespace App\Modules\Telegram\Domain\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'publication_id', 'generation', 'bot_id', 'poll_id', 'message_id',
    'status', 'send_started_at', 'published_at', 'closed_at', 'last_error',
    'vote_epoch', 'last_vote_received_at', 'terms_hash',
])]
final class TelegramEventPoll extends Model
{
    protected $attributes = ['status' => 'pending', 'vote_epoch' => 1];

    public function publication(): BelongsTo
    {
        return $this->belongsTo(TelegramEventPublication::class, 'publication_id');
    }

    protected function casts(): array
    {
        return [
            'generation' => 'integer',
            'vote_epoch' => 'integer',
            'last_vote_received_at' => 'immutable_datetime',
            'message_id' => 'integer',
            'send_started_at' => 'immutable_datetime',
            'published_at' => 'immutable_datetime',
            'closed_at' => 'immutable_datetime',
        ];
    }
}
