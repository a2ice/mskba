<?php

namespace App\Modules\VenueBooking\Application\Services;

use App\Modules\Identity\Application\Services\PersonalDataDistributionConsentService;
use App\Modules\Identity\Domain\Enums\UserRegistrationChannelEnum;
use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Identity\Domain\Models\UserConsent;

/** A contact-first identity may discuss its own inquiry without becoming a confirmed profile. */
final class RentalInquiryCustomerAccess
{
    public const SOURCE = RegisterRentalInquiryCustomer::CONSENT_SOURCE;

    public function allows(User $user): bool
    {
        $user = $user->canonical();
        if ($user->isBlocked() || $user->trashed() || $user->isAnonymized()) {
            return false;
        }
        if ($user->isConfirmed()) {
            return true;
        }

        return $user->status === UserStatusEnum::UNCONFIRMED
            && $user->registration_channel === UserRegistrationChannelEnum::SITE_CONTACT_FIRST
            && filled(trim((string) $user->profile?->first_name))
            && $user->hasVerifiedPrimaryContact()
            && ! app(PersonalDataDistributionConsentService::class)->requiresSetup($user)
            && $user->consents()->where('type', UserConsent::TYPE_PERSONAL_DATA_PROCESSING)
                ->where('source', self::SOURCE)->whereNull('revoked_at')->exists();
    }
}
