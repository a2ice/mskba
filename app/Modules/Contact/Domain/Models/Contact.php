<?php

namespace App\Modules\Contact\Domain\Models;

use App\Modules\Audit\Domain\Traits\Auditable;
use App\Modules\Contact\Domain\Enums\ContactTypeEnum;
use App\Modules\Contact\Domain\ValueObjects\ContactValue;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Fillable([
    'contactable_type',
    'contactable_id',
    'type',
    'value',
    'label',
    'comment',
    'is_primary',
    'is_public',
    'verified_at',
    'meta',
])]
class Contact extends Model
{
    use Auditable { shouldWriteAuditLog as private baseShouldWriteAuditLog; }
    use SoftDeletes;

    protected function shouldWriteAuditLog(): bool
    {
        return $this->contactable_type !== 'contextual_action_intent' && $this->baseShouldWriteAuditLog();
    }

    protected $hidden = ['comment', 'is_rental_contact'];

    protected static function booted(): void
    {
        static::saving(function (Contact $contact): void {
            if ($contact->type === ContactTypeEnum::EMAIL || $contact->type === ContactTypeEnum::EMAIL->value) {
                $contact->value = (new ContactValue(ContactTypeEnum::EMAIL, (string) $contact->value))->value();
            }

            // Never retain an explicit rental destination after replacing the address
            // or invalidating its verification. Do not silently reassign it.
            if ($contact->is_rental_contact && ($contact->verified_at === null
                || $contact->type !== ContactTypeEnum::EMAIL
                || ($contact->exists && $contact->isDirty(['type', 'value', 'contactable_id', 'contactable_type'])))) {
                $contact->is_rental_contact = false;
            }

            // Preserve evidence of earlier verified ownership when a contact is removed.
            if (($contact->verified_at !== null || ($contact->exists && $contact->getRawOriginal('verified_at') !== null))
                && $contact->contactable_type === 'user'
                && in_array($contact->type, [ContactTypeEnum::EMAIL, ContactTypeEnum::PHONE], true)) {
                $contact->ownership_reserved = true;
            }
        });
    }

    public function contactable(): MorphTo
    {
        return $this->morphTo();
    }

    public function verifications(): HasMany
    {
        return $this->hasMany(ContactVerification::class);
    }

    public function hasBeenVerified(): bool
    {
        return $this->verified_at !== null;
    }

    public function displayValue(): string
    {
        if (! in_array($this->type, [ContactTypeEnum::TELEGRAM, ContactTypeEnum::VK], true)) {
            return $this->value;
        }

        if ($this->type === ContactTypeEnum::TELEGRAM && filled($this->meta['username'] ?? null)) {
            return '@'.ltrim((string) $this->meta['username'], '@');
        }

        $name = trim(implode(' ', array_filter([
            $this->meta['first_name'] ?? null,
            $this->meta['last_name'] ?? null,
        ])));

        if ($name !== '') {
            return $name;
        }

        return ($this->type === ContactTypeEnum::TELEGRAM ? 'Telegram ID ' : 'VK ID ').$this->value;
    }

    protected function isVerified(): Attribute
    {
        return Attribute::get(
            fn (): bool => $this->hasBeenVerified(),
        );
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => ContactTypeEnum::class,
            'is_primary' => 'boolean',
            'is_public' => 'boolean',
            'is_rental_contact' => 'boolean',
            'verified_at' => 'datetime',
            'ownership_reserved' => 'boolean',
            'meta' => 'array',
        ];
    }
}
