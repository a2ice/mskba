<?php

namespace App\Modules\Invitation\Domain\ValueObjects;

use App\Modules\Invitation\Domain\Enums\InvitationCategoryEnum;
use App\Modules\Invitation\Domain\Enums\InvitationRecipientModeEnum;
use App\Modules\Invitation\Domain\Enums\InvitationPurposeEnum;
use InvalidArgumentException;

final readonly class InvitationDescriptor
{
    public function __construct(
        public InvitationContext $context,
        public InvitationRecipient $recipient,
    ) {
        if ($context->category === InvitationCategoryEnum::ADMINISTRATIVE
            && in_array($recipient->mode, [InvitationRecipientModeEnum::OPEN_LINK, InvitationRecipientModeEnum::SINGLE_USE_LINK], true)) {
            throw new InvalidArgumentException('Administrative invitations require a restricted recipient.');
        }
        if ($context->purpose === InvitationPurposeEnum::EVENT_ATTENDANCE
            && ! in_array($recipient->mode, [InvitationRecipientModeEnum::CANONICAL_USER, InvitationRecipientModeEnum::SINGLE_USE_LINK], true)) {
            throw new InvalidArgumentException('Attendance invitations must address exactly one participant.');
        }
        if ($context->purpose === InvitationPurposeEnum::EXTERNAL_RENTAL_EVENT_LINK
            && $recipient->mode !== InvitationRecipientModeEnum::CANONICAL_USER) {
            throw new InvalidArgumentException('Rental link invitations require an identified recipient.');
        }
        if ($recipient->mode === InvitationRecipientModeEnum::SINGLE_USE_LINK
            && ! in_array($context->purpose, [InvitationPurposeEnum::EVENT_ATTENDANCE, InvitationPurposeEnum::EVENT_PARTICIPATION], true)) {
            throw new InvalidArgumentException('This single-use link is reserved for event participation or attendance invitations.');
        }
    }
}
