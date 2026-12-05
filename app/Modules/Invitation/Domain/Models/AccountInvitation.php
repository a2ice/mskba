<?php

namespace App\Modules\Invitation\Domain\Models;

use App\Modules\Contact\Domain\Enums\ContactTypeEnum;
use App\Modules\Contract\Domain\Models\ContractMembership;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Invitation\Domain\Enums\InvitationCategoryEnum;
use App\Modules\Invitation\Domain\Enums\InvitationContextKindEnum;
use App\Modules\Invitation\Domain\Enums\InvitationDecisionStatusEnum;
use App\Modules\Invitation\Domain\Enums\InvitationPurposeEnum;
use App\Modules\Invitation\Domain\ValueObjects\InvitationContext;
use App\Modules\Invitation\Domain\ValueObjects\InvitationDescriptor;
use App\Modules\Invitation\Domain\ValueObjects\InvitationRecipient;
use App\Modules\Invitation\Domain\Enums\InvitationInteractionStatusEnum;
use App\Modules\Venue\Domain\Models\Venue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AccountInvitation extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'sent_at' => 'datetime',
            'viewed_at' => 'datetime',
            'interested_at' => 'datetime',
            'registered_at' => 'datetime',
            'contact_verified_at' => 'datetime',
            'completed_at' => 'datetime',
            'revoked_at' => 'datetime',
            'views_count' => 'integer',
            'proposed_permissions' => 'array',
        ];
    }

    /** Existing persisted administrative adapter, not an unrestricted context model. */
    public function isVenueAdministration(): bool
    {
        return $this->scope_type === 'venue'
            && (int) $this->scope_id > 0
            && in_array($this->role, ['owner', 'staff', 'manager', 'booking_operator'], true)
            && $this->contact_type === ContactTypeEnum::EMAIL->value
            && is_string($this->contact_value)
            && filter_var($this->contact_value, FILTER_VALIDATE_EMAIL) !== false;
    }

    public function descriptor(): InvitationDescriptor
    {
        if (! $this->isVenueAdministration()) {
            throw new \LogicException('Unsupported administrative invitation record.');
        }

        return new InvitationDescriptor(
            new InvitationContext(
                InvitationCategoryEnum::ADMINISTRATIVE,
                InvitationContextKindEnum::VENUE,
                (int) $this->scope_id,
                InvitationPurposeEnum::VENUE_REPRESENTATION,
            ),
            InvitationRecipient::contact(ContactTypeEnum::EMAIL, $this->contact_value),
        );
    }

    public function grantedMembership(): BelongsTo
    {
        return $this->belongsTo(ContractMembership::class, 'granted_membership_id');
    }

    public function issuer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function acceptedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'accepted_user_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(AccountInvitationEvent::class, 'invitation_id')->orderBy('id');
    }

    public function targetName(): string
    {
        return match ($this->scope_type) {
            'venue' => Venue::query()->find($this->scope_id)?->name ?? 'Площадка удалена',
            default => 'Объект #'.$this->scope_id,
        };
    }

    public function isExpired(): bool
    {
        return $this->expires_at->isPast();
    }

    public function effectiveStatus(): string
    {
        return $this->status === 'pending' && $this->accepted_user_id === null && $this->isExpired()
            ? 'expired' : $this->status;
    }

    public function canManageLink(): bool
    {
        return $this->status === 'pending' && $this->accepted_user_id === null;
    }

    public function canRevokeLink(): bool
    {
        return $this->accepted_user_id === null && in_array($this->status, ['pending', 'declined'], true);
    }

    public function canRestoreLink(): bool
    {
        return $this->status === 'revoked' && $this->accepted_user_id === null;
    }

    public function systemStatusLabel(): string
    {
        if ($this->status === 'revoked') {
            return 'Аннулировано';
        }

        $restored = $this->getAttribute('has_restoration');
        if ($restored === null) {
            $restored = $this->relationLoaded('events')
                ? $this->events->contains('event', 'restored')
                : $this->events()->where('event', 'restored')->exists();
        }

        return $restored ? 'Восстановлено' : 'Активно';
    }

    /**
     * Recipient response, independent of delivery and domain completion.
     * Acceptance of a legacy invitation remains valid after link expiry.
     */
    public function decisionStatus(): InvitationDecisionStatusEnum
    {
        return match (true) {
            $this->accepted_user_id !== null => InvitationDecisionStatusEnum::ACCEPTED,
            $this->status === 'revoked' => InvitationDecisionStatusEnum::REVOKED,
            $this->status === 'declined' => InvitationDecisionStatusEnum::DECLINED,
            $this->isExpired() => InvitationDecisionStatusEnum::EXPIRED,
            default => InvitationDecisionStatusEnum::PENDING,
        };
    }

    /** Technical interaction is not a recipient response or proof of identity. */
    public function interactionStatus(): InvitationInteractionStatusEnum
    {
        return match (true) {
            $this->interested_at !== null => InvitationInteractionStatusEnum::INTERESTED,
            $this->viewed_at !== null => InvitationInteractionStatusEnum::VIEWED,
            $this->sent_at !== null => InvitationInteractionStatusEnum::SENT,
            default => InvitationInteractionStatusEnum::CREATED,
        };
    }

    public function invitationStatusLabel(): string
    {
        $decision = $this->decisionStatus();

        return $decision === InvitationDecisionStatusEnum::PENDING
            ? $this->interactionStatus()->label()
            : $decision->label();
    }

    public function statusLabel(): string
    {
        return match ($this->effectiveStatus()) {
            'pending' => 'Ожидает завершения',
            'expired' => 'Срок истёк',
            'completed' => 'Завершено',
            'revoked' => 'Отозвано',
            'declined' => 'Отклонено',
            default => 'Неизвестно',
        };
    }

    public function progressLabel(): string
    {
        return match ($this->progress) {
            'created' => 'Создано',
            'sent' => 'Отправлено',
            'viewed' => 'Просмотрено',
            'interested' => 'Заинтересован',
            'registered' => 'Аккаунт создан',
            'contact_verified' => 'Контакт подтверждён',
            'awaiting_account' => 'Ожидается подтверждение аккаунта',
            'awaiting_authorization' => 'Ожидается согласование полномочий',
            'awaiting_ownership' => 'Ожидается проверка владения',
            'completed' => 'Процедура завершена',
            default => '—',
        };
    }
}
