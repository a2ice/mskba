<?php

namespace App\Modules\Invitation\Domain\ValueObjects;

use App\Modules\Invitation\Domain\Enums\InvitationCategoryEnum as Category;
use App\Modules\Invitation\Domain\Enums\InvitationContextKindEnum as Kind;
use App\Modules\Invitation\Domain\Enums\InvitationPurposeEnum as Purpose;
use InvalidArgumentException;

/** Routing contract, not authorization or domain membership. */
final readonly class InvitationContext
{
    public function __construct(
        public Category $category,
        public Kind $kind,
        public ?int $entityId,
        public Purpose $purpose,
    ) {
        if ($kind === Kind::PERSONAL ? $entityId !== null : ($entityId === null || $entityId < 1)) {
            throw new InvalidArgumentException('Invalid invitation context entity.');
        }

        [$expectedCategory, $expectedPurposes] = match ($kind) {
            Kind::VENUE => [Category::ADMINISTRATIVE, [Purpose::VENUE_REPRESENTATION]],
            Kind::VENUE_BOOKING => [Category::ADMINISTRATIVE, [Purpose::RENTAL_REQUEST]],
            Kind::EVENT => [Category::USER, [Purpose::EVENT_PARTICIPATION, Purpose::EVENT_ATTENDANCE, Purpose::EXTERNAL_RENTAL_EVENT_LINK]],
            Kind::TEAM, Kind::SECTION => [Category::USER, [Purpose::GROUP_MEMBERSHIP]],
            Kind::PERSONAL => [Category::USER, [Purpose::PERSONAL_CONNECTION]],
        };
        if ($category !== $expectedCategory || ! in_array($purpose, $expectedPurposes, true)) {
            throw new InvalidArgumentException('Invalid invitation category/context/purpose combination.');
        }
    }
}
