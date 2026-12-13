<?php

namespace App\Modules\Telegram\Domain\Models;

use App\Modules\Event\Domain\Models\Event;
use App\Modules\Telegram\Domain\Enums\TelegramEventPublicationMode;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'event_id',
    'mode',
    'pending_action',
    'chat_id',
    'message_id',
    'status',
    'last_error',
    'content_hash',
    'send_started_at',
    'published_at',
    'synced_at',
])]
final class TelegramEventPublication extends Model
{
    protected $attributes = ['mode' => 'card'];

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    public function polls(): HasMany
    {
        return $this->hasMany(TelegramEventPoll::class, 'publication_id');
    }

    protected function casts(): array
    {
        return [
            'mode' => TelegramEventPublicationMode::class,
            'message_id' => 'integer',
            'published_at' => 'immutable_datetime',
            'synced_at' => 'immutable_datetime',
            'send_started_at' => 'immutable_datetime',
        ];
    }
}
