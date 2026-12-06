<?php

namespace App\Modules\Invitation\Domain\ValueObjects;

use App\Modules\Contact\Domain\Enums\ContactTypeEnum;
use App\Modules\Contact\Domain\ValueObjects\ContactValue;
use App\Modules\Invitation\Domain\Enums\InvitationRecipientModeEnum;
use InvalidArgumentException;

/** Address only, never proof of identity. Do not serialize private contact values into public cards or audit events. */
final readonly class InvitationRecipient
{
    private function __construct(
        public InvitationRecipientModeEnum $mode,
        public ?int $userId = null,
        public ?ContactTypeEnum $contactType = null,
        public ?string $contactValue = null,
    ) {}

    // Issuing adapter resolves canonical identity.
    public static function user(int $canonicalUserId): self
    {
        if ($canonicalUserId < 1) {
            throw new InvalidArgumentException('A user recipient requires a positive identity ID.');
        }

        return new self(InvitationRecipientModeEnum::CANONICAL_USER, userId: $canonicalUserId);
    }

    public static function contact(ContactTypeEnum $type, string $value): self
    {
        return new self(
            InvitationRecipientModeEnum::FIXED_CONTACT,
            contactType: $type,
            contactValue: (new ContactValue($type, $value))->value(),
        );
    }

    /** Unassigned individual invitation; still not proof of contact or identity. */
    public static function singleUseLink(): self
    {
        return new self(InvitationRecipientModeEnum::SINGLE_USE_LINK);
    }

    public static function openLink(): self
    {
        return new self(InvitationRecipientModeEnum::OPEN_LINK);
    }
}
