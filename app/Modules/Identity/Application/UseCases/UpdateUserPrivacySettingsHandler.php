<?php

namespace App\Modules\Identity\Application\UseCases;

use App\Modules\Identity\Application\DTO\PrivacyConsentDTO;
use App\Modules\Identity\Application\Services\PersonalDataDistributionConsentService;
use App\Modules\Identity\Domain\Enums\UserMessengerNotificationPreferenceEnum;
use App\Modules\Identity\Domain\Enums\UserPrivacySettingTypeEnum;
use App\Modules\Identity\Domain\Enums\UserPrivacyVisibilityEnum;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Identity\Domain\Models\UserConsent;
use App\Modules\Identity\Domain\Models\UserNotificationSetting;
use App\Modules\Identity\Domain\Models\UserPrivacySetting;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class UpdateUserPrivacySettingsHandler
{
    public function __construct(
        private readonly PersonalDataDistributionConsentService $distributionConsents,
    ) {}

    /**
     * @param  array<string, array{visibility: string, allowed_user_ids?: array<int, int>}>  $settings
     */
    public function handle(
        User $user,
        array $settings,
        ?UserMessengerNotificationPreferenceEnum $messengerNotifications,
        ?UserMessengerNotificationPreferenceEnum $emailNotifications,
        ?PrivacyConsentDTO $distributionConsentEvidence = null,
    ): void {
        $user = $user->canonical();

        DB::transaction(function () use (
            $user,
            $settings,
            $messengerNotifications,
            $emailNotifications,
            $distributionConsentEvidence,
        ): void {
            $lockedUser = User::query()
                ->whereKey($user->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            foreach (UserPrivacySettingTypeEnum::cases() as $type) {
                if (! array_key_exists($type->value, $settings)) {
                    continue;
                }

                $data = $settings[$type->value];
                $visibility = UserPrivacyVisibilityEnum::from($data['visibility']);

                $setting = UserPrivacySetting::query()->firstOrNew(
                    ['user_id' => $lockedUser->getKey(), 'type' => $type->value],
                );
                if ($setting->visibility !== $visibility) {
                    $setting->admin_public_access = false;
                }
                $setting->visibility = $visibility;
                $setting->save();

                $allowedUserIds = $visibility === UserPrivacyVisibilityEnum::SELECTED_USERS
                    ? array_values(array_unique($data['allowed_user_ids'] ?? []))
                    : [];

                $setting->allowedUsers()->sync($allowedUserIds);
            }

            if ($lockedUser->personal_data_distribution_required_at !== null) {
                $this->syncDistributionConsent(
                    $lockedUser,
                    $distributionConsentEvidence,
                );
            }

            if ($messengerNotifications !== null || $emailNotifications !== null) {
                $notificationSettings = UserNotificationSetting::query()->firstOrNew(['user_id' => $lockedUser->getKey()]);
                $notificationSettings->messenger_notifications = $messengerNotifications ?? $notificationSettings->messenger_notifications ?? UserMessengerNotificationPreferenceEnum::ALL;
                $notificationSettings->email_notifications = $emailNotifications ?? $notificationSettings->email_notifications ?? UserMessengerNotificationPreferenceEnum::ALL;
                $notificationSettings->save();
            }
        }, 3);

        $this->distributionConsents->forget($user);
    }

    private function syncDistributionConsent(
        User $user,
        ?PrivacyConsentDTO $evidence,
    ): void {
        $settings = UserPrivacySetting::query()
            ->where('user_id', $user->getKey())
            ->whereIn(
                'type',
                collect(UserPrivacySettingTypeEnum::distributionTypes())
                    ->map(fn (UserPrivacySettingTypeEnum $type): string => $type->value)
                    ->all(),
            )
            ->get()
            ->keyBy(fn (UserPrivacySetting $setting): string => $setting->type->value);

        $selectedValues = collect(UserPrivacySettingTypeEnum::distributionTypes())
            ->filter(function (UserPrivacySettingTypeEnum $type) use ($settings, $user): bool {
                $visibility = $settings->get($type->value)?->visibility ?? $type->defaultVisibility();

                return $visibility === UserPrivacyVisibilityEnum::EVERYONE
                    && (! $settings->get($type->value)?->admin_public_access
                        || in_array($type->value, $this->distributionConsents->allowedTypeValues($user), true));
            })
            ->map(fn (UserPrivacySettingTypeEnum $type): string => $type->value)
            ->values()
            ->all();

        $activeConsent = $user->consents()
            ->where('type', UserConsent::TYPE_PERSONAL_DATA_DISTRIBUTION)
            ->whereNull('revoked_at')
            ->latest('accepted_at')
            ->latest('id')
            ->first();

        $currentAllowed = is_array($activeConsent?->payload)
            ? ($activeConsent->payload['allowed_types'] ?? [])
            : [];
        $currentAllowed = $this->normalizeDistributionTypes(
            is_array($currentAllowed) ? $currentAllowed : [],
        );

        $requiresAcceptance = $this->distributionConsents->requiresFreshAcceptance(
            $activeConsent,
            $currentAllowed,
            $selectedValues,
        );
        $requiresReplacement = $currentAllowed !== $selectedValues
            || $requiresAcceptance
            || ($activeConsent !== null && $selectedValues === []);

        if ($requiresReplacement) {
            if ($requiresAcceptance && $evidence === null) {
                throw new InvalidArgumentException(
                    'Для публичного распространения данных требуется отдельное согласие.',
                );
            }

            $now = now();

            $user->consents()
                ->where('type', UserConsent::TYPE_PERSONAL_DATA_DISTRIBUTION)
                ->whereNull('revoked_at')
                ->update([
                    'revoked_at' => $now,
                    'updated_at' => $now,
                ]);

            if ($selectedValues !== [] && $evidence === null && $activeConsent !== null) {
                // A narrower scope is a partial withdrawal, not a new acceptance.
                // Keep the original evidence and its date, with an explicit link
                // to the historical record rather than modifying that record.
                $payload = $activeConsent->payload;
                $payload['allowed_types'] = $selectedValues;
                $payload['narrowed_from_consent_id'] = $activeConsent->getKey();
                $payload['narrowed_at'] = $now->toIso8601String();

                $user->consents()->create([
                    'type' => UserConsent::TYPE_PERSONAL_DATA_DISTRIBUTION,
                    'document_version' => $activeConsent->document_version,
                    'accepted_at' => $activeConsent->accepted_at,
                    'source' => $activeConsent->source,
                    'ip_address' => $activeConsent->ip_address,
                    'user_agent' => $activeConsent->user_agent,
                    'payload' => $payload,
                ]);
            } elseif ($selectedValues !== [] && $evidence !== null) {
                $profile = $user->profile()->first();
                $verifiedContact = $user->identityContactsQuery()
                    ->whereNotNull('verified_at')
                    ->orderByDesc('is_primary')
                    ->orderByDesc('verified_at')
                    ->first();

                $user->consents()->create([
                    'type' => UserConsent::TYPE_PERSONAL_DATA_DISTRIBUTION,
                    'document_version' => $evidence->documentVersion,
                    'accepted_at' => $evidence->acceptedAt,
                    'source' => $evidence->source,
                    'ip_address' => $evidence->ipAddress,
                    'user_agent' => $evidence->userAgent,
                    'payload' => [
                        'allowed_types' => $selectedValues,
                        'portal_url' => url('/'),
                        'subject' => [
                            'username' => $user->username,
                            'first_name' => $profile?->first_name,
                            'last_name' => $profile?->last_name,
                            'middle_name' => $profile?->middle_name,
                            'verified_contact' => $verifiedContact?->displayValue(),
                        ],
                    ],
                ]);
            }
        }

        if ($user->personal_data_distribution_setup_completed_at === null) {
            $user->forceFill([
                'personal_data_distribution_setup_completed_at' => now(),
            ])->save();
        }
    }

    /**
     * @param  array<int, mixed>  $values
     * @return list<string>
     */
    private function normalizeDistributionTypes(array $values): array
    {
        return collect(UserPrivacySettingTypeEnum::distributionTypes())
            ->filter(fn (UserPrivacySettingTypeEnum $type): bool => in_array($type->value, $values, true))
            ->map(fn (UserPrivacySettingTypeEnum $type): string => $type->value)
            ->values()
            ->all();
    }
}
