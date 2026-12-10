<?php

namespace App\Modules\Invitation\Domain\Models;

use App\Modules\Contact\Domain\Enums\ContactTypeEnum;
use App\Modules\Contract\Domain\Models\ContractMembership;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Invitation\Domain\Enums\InvitationCategoryEnum;
use App\Modules\Invitation\Domain\Enums\InvitationContextKindEnum;
use App\Modules\Invitation\Domain\Enums\InvitationDecisionStatusEnum;
use App\Modules\Invitation\Domain\Enums\InvitationPurposeEnum;
use App\Modules\Invitation\Domain\Enums\InvitationOutcomeEnum;
use App\Modules\Invitation\Domain\Enums\InvitationRecipientModeEnum;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;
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

    protected $hidden = ['token_ciphertext', 'source_visitor_hash', 'source_viewer_user_id'];

    protected $attributes = [
        'category' => 'administrative',
        'purpose' => 'venue_representation',
        'recipient_mode' => 'fixed_contact',
    ];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'token_ciphertext' => 'encrypted',
            'sent_at' => 'datetime',
            'viewed_at' => 'datetime',
            'interested_at' => 'datetime',
            'registered_at' => 'datetime',
            'contact_verified_at' => 'datetime',
            'completed_at' => 'datetime',
            'revoked_at' => 'datetime',
            'accepted_at' => 'datetime',
            'declined_at' => 'datetime',
            'recipient_user_id' => 'integer',
            'source_viewer_user_id' => 'integer',
            'declined_by_user_id' => 'integer',
            'views_count' => 'integer',
            'proposed_permissions' => 'array',
        ];
    }

    public function scopeVenueAdministration(Builder $query): Builder
    {
        return $query->where('category', 'administrative')
            ->where('purpose', 'venue_representation')->where('recipient_mode', 'fixed_contact')
            ->where('scope_type', 'venue')->whereIn('role', ['owner', 'staff', 'manager', 'booking_operator'])
            ->where('contact_type', 'email')->whereNull('recipient_user_id');
    }

    /** Existing persisted administrative adapter, not an unrestricted context model. */
    public function isVenueAdministration(): bool
    {
        return $this->category === 'administrative'
            && $this->purpose === 'venue_representation'
            && $this->recipient_mode === 'fixed_contact'
            && $this->recipient_user_id === null
            && $this->scope_type === 'venue'
            && (int) $this->scope_id > 0
            && in_array($this->role, ['owner', 'staff', 'manager', 'booking_operator'], true)
            && $this->contact_type === ContactTypeEnum::EMAIL->value
            && is_string($this->contact_value)
            && filter_var($this->contact_value, FILTER_VALIDATE_EMAIL) !== false;
    }

    public function descriptor(): InvitationDescriptor
    {
        $mode = InvitationRecipientModeEnum::from($this->recipient_mode);
        $recipient = match ($mode) {
            InvitationRecipientModeEnum::CANONICAL_USER => $this->recipient_user_id !== null
                && $this->contact_type === null && $this->contact_value === null
                ? InvitationRecipient::user($this->recipient_user_id)
                : throw new InvalidArgumentException('Malformed user recipient.'),
            InvitationRecipientModeEnum::FIXED_CONTACT => $this->recipient_user_id === null
                && is_string($this->contact_type) && is_string($this->contact_value)
                ? InvitationRecipient::contact(ContactTypeEnum::from($this->contact_type), $this->contact_value)
                : throw new InvalidArgumentException('Malformed contact recipient.'),
            InvitationRecipientModeEnum::OPEN_LINK => $this->recipient_user_id === null
                && $this->contact_type === null && $this->contact_value === null
                ? InvitationRecipient::openLink()
                : throw new InvalidArgumentException('Malformed open-link recipient.'),
            InvitationRecipientModeEnum::SINGLE_USE_LINK => $this->recipient_user_id === null
                && $this->contact_type === null && $this->contact_value === null
                ? InvitationRecipient::singleUseLink()
                : throw new InvalidArgumentException('Malformed single-use link recipient.'),
        };

        return new InvitationDescriptor(
            new InvitationContext(
                InvitationCategoryEnum::from($this->category),
                InvitationContextKindEnum::from($this->scope_type),
                $this->scope_id === null ? null : (int) $this->scope_id,
                InvitationPurposeEnum::from($this->purpose),
            ),
            $recipient,
        );
    }

    public function scopeEventParticipation(Builder $query): Builder
    {
        return $query->where('category', 'user')->where('purpose', 'event_participation')
            ->where('scope_type', 'event')->whereNotNull('scope_id')
            ->where(fn (Builder $q) => $q
                ->where(fn (Builder $r) => $r->where('recipient_mode', 'canonical_user')->whereNotNull('recipient_user_id'))
                ->orWhere(fn (Builder $r) => $r->where('recipient_mode', 'single_use_link')->whereNull('recipient_user_id')))
            ->whereNull('role')->whereNull('granted_membership_id')
            ->whereNull('contact_type')->whereNull('contact_value');
    }

    public function isEventParticipation(): bool
    {
        return $this->category === 'user' && $this->scope_type === 'event'
            && $this->purpose === 'event_participation' && (int) $this->scope_id > 0
            && (($this->recipient_mode === 'canonical_user' && $this->recipient_user_id !== null)
                || ($this->recipient_mode === 'single_use_link' && $this->recipient_user_id === null))
            && $this->role === null && $this->granted_membership_id === null
            && $this->contact_type === null && $this->contact_value === null;
    }

    public function scopeExternalRentalEventLink(Builder $query): Builder
    {
        return $query->where('category', 'user')->where('purpose', 'external_rental_event_link')
            ->where('scope_type', 'event')->where('scope_id', '>', 0)
            ->where('recipient_mode', 'canonical_user')->whereNotNull('recipient_user_id')
            ->whereNull('role')->whereNull('granted_membership_id')
            ->whereNull('contact_type')->whereNull('contact_value');
    }

    public function isExternalRentalEventLink(): bool
    {
        return $this->category === 'user' && $this->purpose === 'external_rental_event_link'
            && $this->scope_type === 'event' && (int) $this->scope_id > 0
            && $this->recipient_mode === 'canonical_user' && $this->recipient_user_id !== null
            && $this->role === null && $this->granted_membership_id === null
            && $this->contact_type === null && $this->contact_value === null;
    }

    public function scopePersonalFriend(Builder $query): Builder
    {
        return $query->where('category', 'user')->where('purpose', 'personal_connection')
            ->where('scope_type', 'personal')->whereNull('scope_id')
            ->where('recipient_mode', 'canonical_user')->whereNotNull('recipient_user_id')
            ->whereNull('role')->whereNull('granted_membership_id')
            ->whereNull('contact_type')->whereNull('contact_value');
    }

    public function isPersonalFriend(): bool
    {
        return $this->category === 'user' && $this->purpose === 'personal_connection'
            && $this->scope_type === 'personal' && $this->scope_id === null
            && $this->recipient_mode === 'canonical_user' && $this->recipient_user_id !== null
            && $this->role === null && $this->granted_membership_id === null
            && $this->contact_type === null && $this->contact_value === null;
    }

    public function scopeSectionTrainee(Builder $query): Builder
    {
        return $query->where('category', 'user')->where('purpose', 'group_membership')
            ->where('scope_type', 'section')->where('scope_id', '>', 0)
            ->where('recipient_mode', 'canonical_user')->whereNotNull('recipient_user_id')
            ->whereNull('role')->whereNull('granted_membership_id')
            ->whereNull('contact_type')->whereNull('contact_value');
    }

    public function isSectionTrainee(): bool
    {
        return $this->category === 'user' && $this->purpose === 'group_membership'
            && $this->scope_type === 'section' && (int) $this->scope_id > 0
            && $this->recipient_mode === 'canonical_user' && $this->recipient_user_id !== null
            && $this->role === null && $this->granted_membership_id === null
            && $this->contact_type === null && $this->contact_value === null;
    }

    public function isEventAttendance(): bool
    {
        return $this->category === InvitationCategoryEnum::USER->value
            && $this->scope_type === InvitationContextKindEnum::EVENT->value
            && $this->purpose === InvitationPurposeEnum::EVENT_ATTENDANCE->value
            && (int) $this->scope_id > 0
            && $this->role === null
            && $this->granted_membership_id === null
            && $this->contact_type === null && $this->contact_value === null
            && (($this->recipient_mode === InvitationRecipientModeEnum::CANONICAL_USER->value && $this->recipient_user_id !== null)
                || ($this->recipient_mode === InvitationRecipientModeEnum::SINGLE_USE_LINK->value && $this->recipient_user_id === null));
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

    public function scopeUnexpired(Builder $query): Builder
    {
        return $query->where(fn (Builder $q) => $q->where('expires_at', '>', now())
            ->orWhere(fn (Builder $unlimited) => $unlimited->whereNull('expires_at')->eventParticipation()));
    }

    public function isExpired(): bool
    {
        return $this->expires_at?->lessThanOrEqualTo(now()) ?? ! $this->isEventParticipation();
    }

    public function expiryLabel(): string
    {
        return $this->expires_at?->setTimezone(config('app.timezone'))->format('d.m.Y H:i') ?? 'До закрытия мероприятия';
    }

    public function effectiveStatus(): string
    {
        return $this->status === 'pending' && $this->accepted_user_id === null && $this->isExpired()
            ? 'expired' : $this->status;
    }

    /** Shared-link continuation is account-scoped, but this is not an RSVP/recipient claim. */
    public function matchesSourceViewer(?User $viewer): bool
    {
        return $this->source_viewer_user_id === null
            || ($viewer !== null && $viewer->canonical()->isSameIdentity((int) $this->source_viewer_user_id));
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
        if ($this->isEventParticipation() && $decision === InvitationDecisionStatusEnum::REVOKED) {
            return 'Отозвано';
        }

        return $decision === InvitationDecisionStatusEnum::PENDING
            ? $this->interactionStatus()->label()
            : $decision->label();
    }

    /** Domain outcome is independent of the delivery and recipient decision. */
    public function outcome(): InvitationOutcomeEnum
    {
        return match ($this->effectiveStatus()) {
            'completed' => InvitationOutcomeEnum::COMPLETED,
            'declined' => InvitationOutcomeEnum::DECLINED,
            'revoked' => InvitationOutcomeEnum::REVOKED,
            'expired' => InvitationOutcomeEnum::EXPIRED,
            'pending' => $this->accepted_user_id === null
                ? InvitationOutcomeEnum::AWAITING_RESPONSE
                : match ($this->progress) {
                    'awaiting_account' => InvitationOutcomeEnum::AWAITING_ACCOUNT,
                    'awaiting_ownership' => InvitationOutcomeEnum::AWAITING_OWNERSHIP,
                    'awaiting_authorization' => InvitationOutcomeEnum::AWAITING_AUTHORIZATION,
                    default => InvitationOutcomeEnum::PENDING,
                },
            default => InvitationOutcomeEnum::PENDING,
        };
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
