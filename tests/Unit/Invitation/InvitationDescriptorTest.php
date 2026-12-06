<?php

namespace Tests\Unit\Invitation;

use App\Modules\Contact\Domain\Enums\ContactTypeEnum;
use App\Modules\Invitation\Domain\Enums\InvitationCategoryEnum as Category;
use App\Modules\Invitation\Domain\Enums\InvitationContextKindEnum as Kind;
use App\Modules\Invitation\Domain\Enums\InvitationPurposeEnum as Purpose;
use App\Modules\Invitation\Domain\Enums\InvitationRecipientModeEnum as Mode;
use App\Modules\Invitation\Domain\ValueObjects\InvitationContext;
use App\Modules\Invitation\Domain\ValueObjects\InvitationDescriptor;
use App\Modules\Invitation\Domain\ValueObjects\InvitationRecipient;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class InvitationDescriptorTest extends TestCase
{
    public function test_recipient_modes_are_mutually_exclusive(): void
    {
        $user = InvitationRecipient::user(5);
        $this->assertSame(Mode::CANONICAL_USER, $user->mode);
        $this->assertSame(5, $user->userId);
        $this->assertNull($user->contactValue);

        $contact = InvitationRecipient::contact(ContactTypeEnum::EMAIL, ' Person@Example.test ');
        $this->assertSame(Mode::FIXED_CONTACT, $contact->mode);
        $this->assertSame('person@example.test', $contact->contactValue);
        $this->assertNull($contact->userId);

        $open = InvitationRecipient::openLink();
        $this->assertSame(Mode::OPEN_LINK, $open->mode);
        $this->assertNull($open->userId);
        $this->assertNull($open->contactType);
        $this->assertNull($open->contactValue);
    }

    public function test_personal_context_has_no_entity(): void
    {
        $context = new InvitationContext(Category::USER, Kind::PERSONAL, null, Purpose::PERSONAL_CONNECTION);
        $this->assertNull($context->entityId);
        $this->expectException(InvalidArgumentException::class);
        new InvitationContext(Category::USER, Kind::PERSONAL, 5, Purpose::PERSONAL_CONNECTION);
    }

    public function test_entity_context_requires_id(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new InvitationContext(Category::USER, Kind::EVENT, null, Purpose::EVENT_PARTICIPATION);
    }

    public function test_user_invitation_cannot_describe_administrative_privilege(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new InvitationContext(Category::USER, Kind::VENUE, 7, Purpose::VENUE_REPRESENTATION);
    }

    public function test_admin_open_link_is_rejected(): void
    {
        $context = new InvitationContext(Category::ADMINISTRATIVE, Kind::VENUE_BOOKING, 7, Purpose::RENTAL_REQUEST);
        $this->expectException(InvalidArgumentException::class);
        new InvitationDescriptor($context, InvitationRecipient::openLink());
    }
}
