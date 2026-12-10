<?php

namespace App\Modules\Identity\Application\Services;

use App\Modules\Identity\Domain\Enums\UserPrivacySettingTypeEnum;
use App\Modules\Identity\Domain\Enums\UserPrivacyVisibilityEnum;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Notification\Application\Services\DirectMessageBlockService;

final class UserPrivacyAccessService
{
    public function __construct(
        private readonly PersonalDataDistributionConsentService $distributionConsents,
        private readonly UserConnectionAccessService $connections,
    ) {}

    public function allows(User $subject, ?User $viewer, UserPrivacySettingTypeEnum $type): bool
    {
        $subject = $subject->canonical();
        $viewer = $viewer?->canonical();

        if ($viewer !== null && $viewer->id === $subject->id) {
            return true;
        }

        // Interpersonal blocks override every interaction visibility mode,
        // not just MY_CONNECTIONS. Never extend this to profile/contract ACL.
        if (config('features.invitations.directed_trust_privacy') && $viewer !== null
            && in_array($type, [UserPrivacySettingTypeEnum::MESSAGES, UserPrivacySettingTypeEnum::GROUP_INVITATIONS], true)
            && ($subject->trashed() || $viewer->trashed() || $subject->isAnonymized() || $viewer->isAnonymized()
                || $subject->isBlocked() || $viewer->isBlocked()
                || app(DirectMessageBlockService::class)->blockedBetween($subject, $viewer))) {
            return false;
        }

        // An unfinished user must not leak through default EVERYONE settings.
        if ($this->distributionConsents->requiresSetup($subject)) {
            return false;
        }

        // Authenticated interaction discovery is independent of public profile
        // access. Anonymous discovery still requires effective public visibility.
        if ($type === UserPrivacySettingTypeEnum::DISCOVERABILITY && $viewer === null
            && ! $this->allows($subject, null, UserPrivacySettingTypeEnum::PROFILE)) {
            return false;
        }

        $setting = $subject->privacySettings()
            ->where('type', $type->value)
            ->first();
        $visibility = $setting?->visibility ?? $type->defaultVisibility();

        return match ($visibility) {
            UserPrivacyVisibilityEnum::EVERYONE => ! $type->requiresDistributionConsent()
                || (bool) $setting?->admin_public_access
                || $this->distributionConsents->allows($subject, $type),
            UserPrivacyVisibilityEnum::NOBODY => false,
            UserPrivacyVisibilityEnum::MY_CONNECTIONS => $viewer !== null
                && in_array($type, [UserPrivacySettingTypeEnum::MESSAGES, UserPrivacySettingTypeEnum::GROUP_INVITATIONS], true)
                && $this->connections->allows($subject, $viewer),
            UserPrivacyVisibilityEnum::SELECTED_USERS => $viewer !== null
                && $setting?->allowedUsers()->whereKey($viewer->identityIds())->exists() === true,
        };
    }

    public function allowsDistribution(User $subject, UserPrivacySettingTypeEnum $type): bool
    {
        $subject = $subject->canonical();
        return $this->distributionConsents->allows($subject, $type)
            || (!$this->distributionConsents->requiresSetup($subject)
                && $subject->privacySettings()->where('type', $type->value)
                    ->where('visibility', UserPrivacyVisibilityEnum::EVERYONE->value)
                    ->where('admin_public_access', true)->exists());
    }
}
