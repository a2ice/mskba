<?php

namespace App\Modules\Notification\Domain\Models;

use App\Modules\Audit\Domain\Traits\Auditable;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Notification\Domain\Enums\UserNotificationStatusEnum;
use App\Modules\Notification\Domain\Enums\UserNotificationTypeEnum;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

#[Fillable([
    'user_id',
    'type',
    'status',
    'title',
    'body',
    'action_url',
    'action_text',
    'payload',
    'read_at',
])]
class UserNotification extends Model
{
    use Auditable;

    /** Serialize the personal copy and its audit with irreversible deletion. */
    public function save(array $options = [])
    {
        return DB::transaction(function () use ($options) {
            $owner = User::withTrashed()->whereKey($this->user_id)->lockForUpdate()->first();
            if ($owner?->isAnonymized()) {
                $this->forceFill([
                    'title' => 'deleted', 'body' => 'deleted', 'action_url' => null,
                    'action_text' => null, 'payload' => null, 'status' => UserNotificationStatusEnum::READ,
                ]);
                // Never reintroduce PII through audit of a stale model.
                return static::withoutEvents(fn () => parent::save($options));
            }

            return parent::save($options);
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function markAsRead(): void
    {
        if ($this->status === UserNotificationStatusEnum::READ) {
            return;
        }

        $this->forceFill([
            'status' => UserNotificationStatusEnum::READ,
            'read_at' => now(),
        ])->save();
    }

    public function isNew(): bool
    {
        return $this->status === UserNotificationStatusEnum::NEW;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => UserNotificationTypeEnum::class,
            'status' => UserNotificationStatusEnum::class,
            'payload' => 'array',
            'read_at' => 'datetime',
        ];
    }
}
