<?php

namespace App\Modules\Identity\Domain\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Modules\Audit\Domain\Traits\Auditable;
use App\Modules\Contact\Domain\Models\Contact;
use App\Modules\Identity\Application\Services\BackofficePermissionManager;
use App\Modules\Identity\Domain\Enums\UserOperationalPermissionEnum;
use App\Modules\Identity\Domain\Enums\UserParticipationRoleStatusEnum;
use App\Modules\Identity\Domain\Enums\UserRegistrationChannelEnum;
use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Enums\UserSystemRoleEnum;
use App\Modules\Identity\Domain\Exceptions\UserCannotBeChangedException;
use App\Modules\Identity\Domain\Exceptions\UserProfileAlreadyExistsException;
use App\Modules\Identity\Domain\Models\Participation\PlayerObjectiveAssessment;
use App\Modules\Identity\Domain\Models\Participation\PlayerProfile;
use App\Modules\Identity\Infrastructure\Database\Factories\UserFactory;
use App\Modules\Telegram\Domain\Models\TelegramAccount;
use App\Modules\Vk\Domain\Models\VkAccount;
use Filament\Models\Contracts\FilamentUser;
use Filament\Models\Contracts\HasName;
use Filament\Panel;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\HasApiTokens;

#[Fillable(['username', 'password', 'password_updated_at', 'is_temporary_password', 'first_logged_in_at', 'personal_data_distribution_required_at', 'personal_data_distribution_setup_completed_at', 'status', 'system_role', 'registration_channel'])]
#[Hidden(['password', 'remember_token', 'default_event_cost_comment', 'default_event_time_comment'])]
class User extends Authenticatable implements FilamentUser, HasName
{
    /** @use HasFactory<UserFactory> */
    use Auditable, HasApiTokens, HasFactory, Notifiable, SoftDeletes;

    protected static function newFactory(): UserFactory
    {
        return UserFactory::new();
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'canonical_user_id' => 'integer',
            'identity_authentication_revoked_at' => 'immutable_datetime',
            'show_help_launcher' => 'boolean',
            'password' => 'hashed',
            'is_temporary_password' => 'boolean',
            'is_test_account' => 'boolean',
            'venue_distance_sort_prompt_answered' => 'boolean',
            'test_account_number' => 'integer',
            'password_updated_at' => 'datetime',
            'first_logged_in_at' => 'datetime',
            'personal_data_distribution_required_at' => 'immutable_datetime',
            'personal_data_distribution_setup_completed_at' => 'immutable_datetime',
            'self_deleted_at' => 'immutable_datetime',
            'anonymized_at' => 'immutable_datetime',
            'registration_channel' => UserRegistrationChannelEnum::class,
            'system_role' => UserSystemRoleEnum::class,
            'status' => UserStatusEnum::class,
        ];
    }

    public function isIdentityAuthenticationRevoked(): bool
    {
        return $this->identity_authentication_revoked_at !== null;
    }

    public function canonicalUser(): BelongsTo
    {
        return $this->belongsTo(self::class, 'canonical_user_id');
    }

    public function canonical(): self
    {
        $user = $this;
        $visited = [];

        while ($user->canonical_user_id !== null) {
            if (isset($visited[$user->id])) {
                break;
            }

            $visited[$user->id] = true;
            $next = self::query()->find($user->canonical_user_id);

            if ($next === null) {
                break;
            }

            $user = $next;
        }

        return $user;
    }

    public function aliases(): HasMany
    {
        return $this->hasMany(self::class, 'canonical_user_id');
    }

    /**
     * @return list<int>
     */
    public function identityIds(): array
    {
        $canonical = $this->canonical();

        return self::query()
            ->whereKey($canonical->id)
            ->orWhere('canonical_user_id', $canonical->id)
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->sort()
            ->values()
            ->all();
    }

    public function isSameIdentity(self|int $other): bool
    {
        $otherId = $other instanceof self ? (int) $other->id : $other;

        return in_array($otherId, $this->identityIds(), true);
    }

    public function profile(): HasOne
    {
        return $this->hasOne(Profile::class);
    }

    public function telegramAccount(): HasOne
    {
        return $this->hasOne(TelegramAccount::class)->orderByRaw('CASE WHEN identity_merged_at IS NULL THEN 0 ELSE 1 END')->orderBy('id');
    }

    public function vkAccount(): HasOne
    {
        return $this->hasOne(VkAccount::class)->orderByRaw('CASE WHEN identity_merged_at IS NULL THEN 0 ELSE 1 END')->orderBy('id');
    }

    public function playerProfile(): HasOne
    {
        return $this->hasOne(PlayerProfile::class);
    }

    public function playerObjectiveAssessment(): HasOne
    {
        return $this->hasOne(PlayerObjectiveAssessment::class);
    }

    public function createProfile(array $data): Profile
    {
        if ($this->profile()->exists()) {
            throw new UserProfileAlreadyExistsException;
        }

        if ($this->isBlocked()) {
            throw new UserCannotBeChangedException;
        }

        return $this->profile()->create($data);
    }

    public function participationRoles(bool $isActive = true): HasMany
    {
        return $this->hasMany(UserParticipationRole::class)
            ->when($isActive, function ($query) {
                $query->where('status', UserParticipationRoleStatusEnum::ACTIVE);
            });
    }

    public function managerSpecializations(): BelongsToMany
    {
        return $this->belongsToMany(ManagerSpecialization::class, 'manager_specialization_user')
            ->withPivot('assigned_by')->withTimestamps();
    }

    public function operationalPermissions(): HasMany
    {
        return $this->hasMany(UserOperationalPermission::class);
    }

    public function privacySettings(): HasMany
    {
        return $this->hasMany(UserPrivacySetting::class);
    }

    public function consents(): HasMany
    {
        return $this->hasMany(UserConsent::class);
    }

    public function contacts(): MorphMany
    {
        return $this->morphMany(Contact::class, 'contactable');
    }

    public function identityContactsQuery(): Builder
    {
        return Contact::query()
            ->where('contactable_type', 'user')
            ->whereIn('contactable_id', $this->identityIds());
    }

    public function ownsIdentityContact(Contact $contact): bool
    {
        return $contact->contactable_type === 'user'
            && in_array((int) $contact->contactable_id, $this->identityIds(), true);
    }

    public function fingerprints(): BelongsToMany
    {
        return $this
            ->belongsToMany(UserFingerprint::class, 'user_fingerprint_user')
            ->withPivot([
                'authentications_count',
                'first_authenticated_at',
                'last_authenticated_at',
            ])
            ->withTimestamps();
    }

    public function primaryEmail(): ?Contact
    {
        $contact = $this->identityContactsQuery()
            ->where('type', 'email')
            ->where('is_primary', true)
            ->first();

        return $contact;
    }

    public function hasVerifiedPrimaryContact(): bool
    {
        return $this->identityContactsQuery()
            ->where('is_primary', true)
            ->whereNotNull('verified_at')
            ->exists();
    }

    /**
     * @throws UserCannotBeChangedException
     */
    public function confirmAccount(): void
    {
        if ($this->status !== UserStatusEnum::UNCONFIRMED) {
            throw new UserCannotBeChangedException('Подтвердить можно только неподтвержденный аккаунт.');
        }

        $this->assertAccountConfirmationRequirements();

        $this->forceFill([
            'status' => UserStatusEnum::CONFIRMED,
        ])->save();
    }

    /**
     * The full account-confirmation invariant also protects administrative status changes.
     *
     * @throws UserCannotBeChangedException
     */
    public function assertAccountConfirmationRequirements(): void
    {
        $missing = $this->missingAccountConfirmationRequirements();
        if (in_array('primary_verified_contact', $missing, true)) {
            throw new UserCannotBeChangedException('Для подтверждения аккаунта нужен подтвержденный основной контакт.');
        }

        if ($missing !== []) {
            throw new UserCannotBeChangedException('Заполни имя, фамилию, дату рождения и пол перед подтверждением аккаунта.');
        }
    }

    /** @return list<string> */
    public function missingAccountConfirmationRequirements(): array
    {
        $profile = $this->profile()->first();
        $missing = [];
        if (! $this->hasVerifiedPrimaryContact()) {
            $missing[] = 'primary_verified_contact';
        }
        foreach (['first_name', 'last_name'] as $field) {
            if (blank(trim((string) $profile?->$field))) {
                $missing[] = $field;
            }
        }
        if ($profile?->birth_date === null || $profile->birth_date->greaterThanOrEqualTo(today())) {
            $missing[] = 'birth_date';
        }
        if ($profile?->gender === null) {
            $missing[] = 'gender';
        }

        return $missing;
    }

    /**
     * @throws UserCannotBeChangedException
     */
    public function blockAccount(): void
    {
        if ($this->trashed()) {
            throw new UserCannotBeChangedException('Удаленный аккаунт нельзя заблокировать.');
        }

        if ($this->status === UserStatusEnum::BLOCKED) {
            return;
        }

        $this->forceFill([
            'status' => UserStatusEnum::BLOCKED,
        ])->save();
    }

    public function hasSystemRole(UserSystemRoleEnum|string $role): bool
    {
        return $this->system_role === $role;
    }

    public function getFilamentName(): string
    {
        if ($this->isAnonymized()) {
            return 'Удалённый пользователь';
        }

        return trim(implode(' ', array_filter([
            $this->profile?->first_name,
            $this->profile?->last_name,
        ]))) ?: (string) $this->username;
    }

    public function canAccessPanel(Panel $panel): bool
    {
        return $panel->getId() === 'backoffice'
            && self::query()->whereKey($this->id)->whereNull('identity_authentication_revoked_at')->exists()
            && app(BackofficePermissionManager::class)->allows(
                $this, UserOperationalPermissionEnum::BACKOFFICE_ACCESS,
            );
    }

    public function isAdmin(bool $isConfirmed = true): bool
    {
        $numericRoleValue = $this->system_role->numericValue();

        return $numericRoleValue >= UserSystemRoleEnum::ADMIN->numericValue() && (! $isConfirmed || $this->isConfirmed());
    }

    public function hasRole(string $role, bool $isActive = true): bool
    {
        return $this->participationRoles()
            ->where('role', $role)
            ->when($isActive, function ($query) {
                $query->where('status', UserParticipationRoleStatusEnum::ACTIVE);
            })
            ->exists();
    }

    public function hasActiveRole(string $role): bool
    {
        return $this->participationRoles()->where('role', $role)->where('status', UserParticipationRoleStatusEnum::ACTIVE)->exists();
    }

    /** User-facing deletion never physically destroys a business identity. */
    public function forceDelete()
    {
        throw new UserCannotBeChangedException('Физическое удаление пользователя недоступно.');
    }

    public function isAnonymized(): bool
    {
        return $this->anonymized_at !== null;
    }

    public function anonymizationFilesPending(): bool
    {
        return $this->isAnonymized()
            && DB::table('user_anonymization_file_cleanup')->where('user_id', $this->id)->exists();
    }

    public function isConfirmed(): bool
    {
        return $this->status === UserStatusEnum::CONFIRMED;
    }

    public function isBlocked(): bool
    {
        return $this->status === UserStatusEnum::BLOCKED;
    }
}
