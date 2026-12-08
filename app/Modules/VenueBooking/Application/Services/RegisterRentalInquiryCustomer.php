<?php

namespace App\Modules\VenueBooking\Application\Services;

use App\Modules\Contact\Application\DTO\CreateContactDTO;
use App\Modules\Contact\Application\Services\ContactOwnership;
use App\Modules\Contact\Application\UseCases\CreateContactForUserHandler;
use App\Modules\Contact\Domain\Enums\ContactTypeEnum;
use App\Modules\Contact\Domain\ValueObjects\ContactValue;
use App\Modules\Identity\Application\DTO\PrivacyConsentDTO;
use App\Modules\Identity\Application\DTO\ProfileDTO;
use App\Modules\Identity\Application\Services\UsernameSuggestionService;
use App\Modules\Identity\Application\UseCases\RegisterUserHandler;
use App\Modules\Identity\Domain\Enums\UserRegistrationChannelEnum;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Identity\Domain\ValueObjects\PasswordVO;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Contact-first signup, not account confirmation or proof of email ownership. */
final readonly class RegisterRentalInquiryCustomer
{
    public const CONSENT_SOURCE = 'contextual_rental_inquiry';

    public function __construct(
        private RegisterUserHandler $register,
        private CreateContactForUserHandler $contacts,
        private ContactOwnership $ownership,
        private UsernameSuggestionService $usernames,
    ) {}

    /** Caller validates the staged inquiry and explicit processing consent. */
    public function handle(string $firstName, string $email, string $password,
        bool $consentAccepted, ?string $ipAddress, ?string $userAgent): User
    {
        $firstName = trim($firstName);
        if ($firstName === '' || mb_strlen($firstName) > 255 || ! $consentAccepted) {
            throw new InvalidArgumentException('Укажите имя и подтвердите согласие на обработку данных.');
        }
        $email = (new ContactValue(ContactTypeEnum::EMAIL, $email))->value();
        PasswordVO::fromString($password);

        return DB::transaction(function () use ($firstName, $email, $password, $ipAddress, $userAgent): User {
            // Reserve the identity before inserting an account. Existing and
            // historically reserved emails must use normal sign-in/recovery.
            $this->ownership->lock(ContactTypeEnum::EMAIL, $email);
            $this->ownership->assertAvailable(ContactTypeEnum::EMAIL, $email, []);
            $user = $this->register->handle(
                username: $this->usernames->suggest($email),
                password: $password,
                profile: new ProfileDTO(firstName: $firstName),
                privacyConsent: new PrivacyConsentDTO(
                    documentVersion: (string) config('legal.personal_data_consent_version'),
                    acceptedAt: CarbonImmutable::now(),
                    source: self::CONSENT_SOURCE,
                    ipAddress: $ipAddress,
                    userAgent: $userAgent,
                ),
                registrationChannel: UserRegistrationChannelEnum::SITE_CONTACT_FIRST,
            );
            $contact = $this->contacts->handle($user, new CreateContactDTO(ContactTypeEnum::EMAIL, $email));
            // Never make an authentication contact public or verified here.
            $contact->forceFill(['is_public' => false])->save();

            return $user->refresh();
        }, 3);
    }
}
