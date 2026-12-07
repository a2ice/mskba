<?php

namespace App\Modules\Invitation\Application\Services;

use App\Modules\Contact\Domain\Enums\ContactTypeEnum;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Invitation\Domain\Enums\InvitationRecipientModeEnum;
use App\Modules\Invitation\Domain\ValueObjects\InvitationRecipient;

/**
 * An identified candidate is not yet a domain-authorized recipient. This
 * policy never verifies a contact or creates membership/participation.
 */
final class InvitationRecipientAccess
{
    public function matchesVerifiedIdentity(InvitationRecipient $recipient, ?User $user): bool
    {
        if ($user === null) {
            return false;
        }
        $user = $user->canonical();
        if ($user->trashed() || $user->isBlocked() || $user->isAnonymized()) {
            return false;
        }

        return match ($recipient->mode) {
            InvitationRecipientModeEnum::CANONICAL_USER => $user->isSameIdentity($recipient->userId),
            // Only email verification is supported in this adapter. Telegram
            // and VK usernames are not platform identity proofs.
            InvitationRecipientModeEnum::FIXED_CONTACT => $recipient->contactType === ContactTypeEnum::EMAIL
                && $user->identityContactsQuery()->where('type', ContactTypeEnum::EMAIL->value)
                    ->where('value', $recipient->contactValue)->whereNotNull('verified_at')->exists(),
            // An unrestricted link is never recipient/contact proof.
            InvitationRecipientModeEnum::OPEN_LINK, InvitationRecipientModeEnum::SINGLE_USE_LINK => false,
        };
    }
}
