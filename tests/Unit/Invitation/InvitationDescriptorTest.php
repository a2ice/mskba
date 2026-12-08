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

    public function test_individual_attendance_descriptor_is_distinct_from_future_participation(): void
    {
        $context = new InvitationContext(Category::USER, Kind::EVENT, 7, Purpose::EVENT_ATTENDANCE);
        $descriptor = new InvitationDescriptor($context, InvitationRecipient::singleUseLink());
        $this->assertSame(Mode::SINGLE_USE_LINK, $descriptor->recipient->mode);
        $this->assertNull($descriptor->recipient->userId);
        $this->assertNull($descriptor->recipient->contactValue);
        $this->assertSame(Mode::CANONICAL_USER, (new InvitationDescriptor($context, InvitationRecipient::user(5)))->recipient->mode);
        $this->expectException(InvalidArgumentException::class);
        new InvitationDescriptor($context, InvitationRecipient::openLink());
    }

    public function test_single_use_participation_descriptor_keeps_its_own_purpose_and_one_recipient(): void
    {
        $context = new InvitationContext(Category::USER, Kind::EVENT, 7, Purpose::EVENT_PARTICIPATION);
        $descriptor = new InvitationDescriptor($context, InvitationRecipient::singleUseLink());
        $this->assertSame(Purpose::EVENT_PARTICIPATION, $descriptor->context->purpose);
        $this->assertSame(Mode::SINGLE_USE_LINK, $descriptor->recipient->mode);
        $this->assertNull($descriptor->recipient->userId);
        $this->assertNull($descriptor->recipient->contactValue);
        $this->assertSame(Mode::CANONICAL_USER, (new InvitationDescriptor($context, InvitationRecipient::user(5)))->recipient->mode);
    }

    public function test_single_use_link_remains_unavailable_for_personal_connection(): void
    {
        $context = new InvitationContext(Category::USER, Kind::PERSONAL, null, Purpose::PERSONAL_CONNECTION);
        $this->expectException(InvalidArgumentException::class);
        new InvitationDescriptor($context, InvitationRecipient::singleUseLink());
    }

    public function test_admin_open_link_is_rejected(): void
    {
        $context = new InvitationContext(Category::ADMINISTRATIVE, Kind::VENUE_BOOKING, 7, Purpose::RENTAL_REQUEST);
        $this->expectException(InvalidArgumentException::class);
        new InvitationDescriptor($context, InvitationRecipient::openLink());
    }
}
