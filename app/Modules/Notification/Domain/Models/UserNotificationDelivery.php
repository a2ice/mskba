<?php

namespace App\Modules\Notification\Domain\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use App\Modules\Identity\Domain\Models\User;
use Illuminate\Support\Facades\DB;

#[Fillable([
    'user_notification_id',
    'channel',
    'status',
    'recipient',
    'external_message_id',
    'attempts',
    'last_error',
    'queued_at',
    'sent_at',
    'failed_at',
])]
final class UserNotificationDelivery extends Model
{
    public function save(array $options = [])
    {
        return DB::transaction(function () use ($options) {
            $ownerId = UserNotification::query()->whereKey($this->user_notification_id)->value('user_id');
            $owner = User::withTrashed()->whereKey($ownerId)->lockForUpdate()->first();
            if ($owner?->isAnonymized()) {
                $this->forceFill([
                    'recipient' => null, 'external_message_id' => null, 'last_error' => null,
                    'status' => $this->status === 'sent' ? 'sent' : 'skipped',
                ]);
            }

            return parent::save($options);
        });
    }

    protected function casts(): array
    {
        return [
            'attempts' => 'integer',
            'queued_at' => 'datetime',
            'sent_at' => 'datetime',
            'failed_at' => 'datetime',
        ];
    }

    public function notification(): BelongsTo
    {
        return $this->belongsTo(UserNotification::class, 'user_notification_id');
    }
}
