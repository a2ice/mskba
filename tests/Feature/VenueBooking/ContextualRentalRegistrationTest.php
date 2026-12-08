<?php

namespace Tests\Feature\VenueBooking;

use App\Modules\Identity\Domain\Enums\UserRegistrationChannelEnum;
use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Enums\UserSystemRoleEnum;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Identity\Domain\Models\UserConsent;
use App\Modules\VenueBooking\Application\Services\RegisterRentalInquiryCustomer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

final class ContextualRentalRegistrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_registration_keeps_profile_incomplete_and_contact_private_and_unverified(): void
    {
        $service = app(RegisterRentalInquiryCustomer::class);
        $user = $service->handle('  Алексей  ', 'rental-user@example.test', 'ExamplePassword123!', true, null, null);
        $this->assertSame(UserStatusEnum::UNCONFIRMED, $user->status);
        $this->assertSame(UserSystemRoleEnum::USER, $user->system_role);
        $this->assertSame(UserRegistrationChannelEnum::SITE_CONTACT_FIRST, $user->registration_channel);
        $this->assertSame('rental-user', $user->username);
        $this->assertSame('Алексей', $user->profile->first_name);
        $this->assertNull($user->profile->last_name);
        $this->assertNull($user->profile->birth_date);
        $this->assertNull($user->profile->gender);
        $this->assertSame(0, $user->participationRoles()->count());
        $contact = $user->contacts()->sole();
        $this->assertTrue($contact->is_primary);
        $this->assertFalse((bool) $contact->is_public);
        $this->assertNull($contact->verified_at);
        $this->assertNotNull($user->personal_data_distribution_required_at);
        $this->assertNull($user->personal_data_distribution_setup_completed_at);
        $this->assertTrue($user->consents()->where('type', UserConsent::TYPE_PERSONAL_DATA_PROCESSING)
            ->where('source', RegisterRentalInquiryCustomer::CONSENT_SOURCE)->exists());
        $this->assertDatabaseCount('venue_rental_pre_requests', 0);
        $this->assertDatabaseCount('venue_bookings', 0);
    }

    public function test_existing_email_and_missing_consent_cannot_create_another_identity(): void
    {
        $service = app(RegisterRentalInquiryCustomer::class);
        $existing = User::factory()->withVerifiedContact()->create();
        $email = $existing->primaryEmail()->value;
        foreach ([[$email, true], ['new-inquiry@example.test', false]] as [$address, $consent]) {
            $count = User::query()->count();
            try {
                $service->handle('Алексей', strtoupper($address), 'ExamplePassword123!', $consent, null, null);
                $this->fail('Registration must be refused.');
            } catch (InvalidArgumentException $exception) {
                $this->assertNotEmpty($exception->getMessage());
            }
            $this->assertSame($count, User::query()->count());
        }
        $this->assertDatabaseCount('venue_rental_pre_requests', 0);
    }
}
