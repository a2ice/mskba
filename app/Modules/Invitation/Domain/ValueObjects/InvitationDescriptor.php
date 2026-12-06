<?php

namespace App\Modules\Invitation\Domain\ValueObjects;

use App\Modules\Invitation\Domain\Enums\InvitationCategoryEnum;
use App\Modules\Invitation\Domain\Enums\InvitationRecipientModeEnum;
use InvalidArgumentException;

final readonly class InvitationDescriptor
{
    public function __construct(
        public InvitationContext $context,
        public InvitationRecipient $recipient,
    ) {
        if ($context->category === InvitationCategoryEnum::ADMINISTRATIVE
            && $recipient->mode === InvitationRecipientModeEnum::OPEN_LINK) {
            throw new InvalidArgumentException('Administrative invitations require a restricted recipient.');
        }
    }
}
