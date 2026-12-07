<?php

namespace App\Modules\Identity\Application\Services;

use App\Modules\Contact\Application\DTO\ConfirmContactVerificationDTO;
use App\Modules\Contact\Application\DTO\CreateContactDTO;
use App\Modules\Contact\Application\Exceptions\ContactVerificationCooldownException;
use App\Modules\Contact\Application\Services\ContactOwnership;
use App\Modules\Contact\Application\UseCases\ConfirmContactVerificationHandler;
use App\Modules\Contact\Application\UseCases\CreateContactForUserHandler;
use App\Modules\Contact\Application\UseCases\StartContactVerificationHandler;
use App\Modules\Contact\Domain\Enums\ContactTypeEnum;
use App\Modules\Contact\Domain\Events\UserContactConfirmed;
use App\Modules\Contact\Domain\Models\Contact;
use App\Modules\Contact\Domain\ValueObjects\ContactValue;
use App\Modules\Identity\Application\DTO\PrivacyConsentDTO;
use App\Modules\Identity\Application\DTO\ProfileDTO;
use App\Modules\Identity\Application\UseCases\RegisterUserHandler;
use App\Modules\Identity\Application\UseCases\UpdatePersonalDataDistributionConsentHandler;
use App\Modules\Identity\Domain\Enums\UserRegistrationChannelEnum;
use App\Modules\Identity\Domain\Models\ContextualActionIntent;
use App\Modules\Identity\Domain\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Reuses the contact verification strategy before creating the account. */
final class ContextualContactRegistration
{
    public const SOURCE = 'contextual_onboarding';

    public function __construct(
        private readonly ContactOwnership $ownership,
        private readonly RegisterUserHandler $register,
        private readonly UsernameSuggestionService $usernames,
        private readonly NicknameSuggestionService $nicknames,
        private readonly CreateContactForUserHandler $contacts,
        private readonly StartContactVerificationHandler $start,
        private readonly ConfirmContactVerificationHandler $confirm,
        private readonly UpdatePersonalDataDistributionConsentHandler $privacy,
        private readonly ContextualActionIntents $intents,
    ) {}

    /** Caller holds the intent row lock. Consent is explicit and versioned. */
    public function startSignup(ContextualActionIntent $row, string $name, string $email, ?string $ip, ?string $agent): bool
    {
        abort_unless(DB::transactionLevel() > 0 && $row->user_id === null && $row->completed_at === null, 409);
        $email = (new ContactValue(ContactTypeEnum::EMAIL, $email))->value();
        $contact = $this->temporaryContact($row);
        if ($contact === null || $contact->value !== $email) {
            $this->intents->discardTemporaryContact($row);
            $contact = Contact::query()->create([
                'contactable_type' => 'contextual_action_intent', 'contactable_id' => $row->id,
                'type' => ContactTypeEnum::EMAIL, 'value' => $email, 'is_public' => false, 'is_primary' => false,
            ]);
        }
        // Do not test account existence until proof of possession.
        // On resend of an already verified address, proceed through the same proof.
        $sent = false;
        if (! $contact->hasBeenVerified()) {
            try {
                $this->start->handle($contact);
                $sent = true;
            } catch (ContactVerificationCooldownException) {
                // A revised name on the same address retains its valid code.
            }
        }
        $row->forceFill([
            'contact_id' => $contact->id,
            'signup' => [
                'first_name' => trim($name), 'email' => $email,
                'document_version' => (string) config('legal.personal_data_consent_version'),
                'accepted_at' => now()->toIso8601String(), 'ip' => $ip, 'agent' => $agent,
            ],
        ])->save();
        return $sent;
    }

    /** Existing authenticated identity: only its own existing or newly added email. */
    public function startExisting(ContextualActionIntent $row, User $user, string $email): bool
    {
        $email = (new ContactValue(ContactTypeEnum::EMAIL, $email))->value();
        $this->intents->bind($row, $user);
        $this->intents->discardTemporaryContact($row);
        $contact = $user->identityContactsQuery()->where('type', ContactTypeEnum::EMAIL)->where('value', $email)->first()
            ?? $this->contacts->handle($user, new CreateContactDTO(ContactTypeEnum::EMAIL, $email));
        abort_unless($user->ownsIdentityContact($contact), 403);
        $sent = false;
        if (! $contact->hasBeenVerified()) {
            try {
                $this->start->handle($contact);
                $sent = true;
            } catch (ContactVerificationCooldownException) {
                // Keep the existing valid code.
            }
        }
        $row->forceFill(['contact_id' => $contact->id, 'signup' => null])->save();
        return $sent;
    }

    /** The caller must commit invalid-code attempts, even if verification fails. */
    public function confirmCode(ContextualActionIntent $row, ?User $signedIn, string $code): ?User
    {
        abort_unless(DB::transactionLevel() > 0 && $row->completed_at === null && $row->contact_id !== null, 409);
        if ($signedIn !== null) {
            $user = $signedIn->canonical();
            $this->intents->bind($row, $user);
            $contact = $user->identityContactsQuery()->findOrFail($row->contact_id);
            if (! $contact->hasBeenVerified()) {
                $this->confirm->handle($contact, new ConfirmContactVerificationDTO($code));
            }
            return $user->fresh();
        }

        abort_unless($row->user_id === null && is_array($row->signup), 403);
        $contact = $this->temporaryContact($row) ?? abort(404);
        if (! $contact->hasBeenVerified()) {
            $this->confirm->handle($contact, new ConfirmContactVerificationDTO($code));
        }
        $signup = $row->signup;
        abort_unless($contact->value === $signup['email']
            && $signup['document_version'] === (string) config('legal.personal_data_consent_version'), 409);
        $this->ownership->lock(ContactTypeEnum::EMAIL, $contact->value);
        try {
            $this->ownership->assertAvailable(ContactTypeEnum::EMAIL, $contact->value, []);
        } catch (InvalidArgumentException) {
            // Verified ownership of an address is not authority to replace an
            // existing login. Existing accounts must use normal authentication.
            $this->intents->discardTemporaryContact($row);
            $row->forceFill(['signup' => null])->save();
            return null;
        }
        // The entire creation and ownership claim is atomic; no account existed
        // before the verification. The unique email constraint remains final.
        $user = DB::transaction(function () use ($row, $contact, $signup): User {
            $user = $this->register->handle(
                username: $this->usernames->suggest($contact->value),
                password: null,
                profile: new ProfileDTO(firstName: $signup['first_name']),
                privacyConsent: new PrivacyConsentDTO(
                    documentVersion: $signup['document_version'],
                    acceptedAt: CarbonImmutable::parse($signup['accepted_at']),
                    source: self::SOURCE, ipAddress: $signup['ip'], userAgent: $signup['agent'],
                ),
                registrationChannel: UserRegistrationChannelEnum::SITE_CONTACT_FIRST,
            );
            $user->forceFill(['nickname' => $this->nicknames->suggest($user)])->save();
            $verified = $this->contacts->handle($user, new CreateContactDTO(ContactTypeEnum::EMAIL, $contact->value));
            $this->ownership->claim($verified);
            $verified->forceFill(['is_public' => false, 'is_primary' => true])->save();
            $this->privacy->handle($user, [], null);
            $this->intents->discardTemporaryContact($row);
            $row->forceFill(['user_id' => $user->id, 'contact_id' => $verified->id,
                'signup' => null, 'created_account_at' => now()])->save();
            DB::afterCommit(static fn () => event(new UserContactConfirmed((int) $user->id, (int) $verified->id)));
            return $user->refresh();
        });
        return $user;
    }

    private function temporaryContact(ContextualActionIntent $row): ?Contact
    {
        return $row->contact_id === null ? null : Contact::query()->where('contactable_type', 'contextual_action_intent')
            ->where('contactable_id', $row->id)->find($row->contact_id);
    }
}
