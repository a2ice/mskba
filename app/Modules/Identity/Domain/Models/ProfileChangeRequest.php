<?php

namespace App\Modules\Identity\Domain\Models;

use App\Modules\Notification\Domain\Models\RequestThread;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable(['user_id', 'scope', 'status', 'original_data', 'proposed_data', 'reason', 'review_reason',
    'reviewed_by_user_id', 'reviewed_at', 'blocked_at', 'unblocked_by_user_id', 'unblocked_at', 'cancelled_at'])]
final class ProfileChangeRequest extends Model
{
    public const SCOPE_ACCOUNT = 'account';

    public const SCOPE_PLAYER = 'player';

    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    public const BLOCKED = 'blocked';

    public const CANCELLED = 'cancelled';

    /** @return array<string, string> */
    public function fieldLabels(): array
    {
        if ($this->scope === self::SCOPE_PLAYER) {
            return ['height_cm' => 'Рост, см', 'experience_started_year' => 'Играю с'];
        }

        $fields = ['first_name' => 'Имя', 'last_name' => 'Фамилия', 'birth_date' => 'Дата рождения', 'gender' => 'Пол'];
        if (array_key_exists('middle_name', $this->proposed_data ?? [])) {
            $fields['middle_name'] = 'Отчество';
        }

        return $fields;
    }

    public function scopeLabel(): string
    {
        return $this->scope === self::SCOPE_PLAYER ? 'Игрок' : 'Профиль';
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(ProfileChangeRequestEvent::class);
    }

    public function thread(): HasOne
    {
        return $this->hasOne(RequestThread::class, 'subject_id')
            ->where('type', 'profile_change');
    }

    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by_user_id');
    }

    protected function casts(): array
    {
        return [
            'original_data' => 'array',
            'proposed_data' => 'array',
            'reviewed_at' => 'datetime',
            'blocked_at' => 'datetime',
            'unblocked_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }
}
