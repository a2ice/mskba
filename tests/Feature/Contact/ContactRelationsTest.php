<?php

namespace Tests\Feature\Contact;

use App\Modules\Contact\Domain\Enums\ContactTypeEnum;
use App\Modules\Contact\Domain\Enums\ContactVerificationChannelEnum;
use App\Modules\Contact\Domain\Enums\ContactVerificationStatusEnum;
use App\Modules\Contact\Presentation\Mail\ContactVerificationCodeMail;
use App\Modules\Identity\Domain\Enums\UserRegistrationChannelEnum;
use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Enums\UserSystemRoleEnum;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Telegram\Domain\Models\TelegramAccount;
use App\Modules\Vk\Domain\Models\VkAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class ContactRelationsTest extends TestCase
{
    use RefreshDatabase;

    public function test_linked_provider_identities_use_one_contacts_workspace(): void
    {
        config([
            'telegram.bot_username' => 'mskba_test_bot',
            'vk.app_id' => '12345',
            'vk.redirect_uri' => 'https://mskba.test/auth/vk/callback',
        ]);

        $user = User::factory()->create();
        TelegramAccount::query()->create([
            'user_id' => $user->id,
            'telegram_user_id' => 123456,
            'username' => 'linked_telegram',
        ]);
        VkAccount::query()->create([
            'user_id' => $user->id,
            'vk_user_id' => '654321',
            'first_name' => 'Иван',
            'last_name' => 'Петров',
        ]);

        $this->actingAs($user)
            ->get(route('account.contacts'))
            ->assertOk()
            ->assertSee('Подтверждённые способы связи и входа')
            ->assertSee('@linked_telegram')
            ->assertSee('Иван Петров')
            ->assertDontSee('option value="telegram"', false)
            ->assertDontSee('option value="vk"', false);
        foreach (['account.telegram', 'account.vk'] as $route) {
            $this->get(route($route))->assertRedirect(route('account.contacts'));
        }
    }

    public function test_contacts_are_private_and_only_first_contact_is_primary(): void
    {
        $user = User::factory()->create([
            'username' => 'account_contact_user',
            'password' => 'password',
            'registration_channel' => UserRegistrationChannelEnum::SEED,
            'system_role' => UserSystemRoleEnum::USER,
            'status' => UserStatusEnum::CONFIRMED,
        ]);

        $response = $this->actingAs($user)->post(route('account.contacts.store'), [
            'type' => ContactTypeEnum::EMAIL->value,
            'value' => 'account-contact@example.test',
            'label' => 'Личный',
        ]);

        $response->assertRedirect(route('account.contacts'));
        $this->assertDatabaseHas('contacts', [
            'contactable_type' => 'user',
            'contactable_id' => $user->id,
            'type' => ContactTypeEnum::EMAIL->value,
            'value' => 'account-contact@example.test',
            'label' => 'Личный',
            'is_primary' => true,
            'is_public' => false,
        ]);
        $this->post(route('account.contacts.store'), [
            'type' => ContactTypeEnum::EMAIL->value,
            'value' => 'second-account-contact@example.test',
        ])->assertRedirect(route('account.contacts'));
        $this->assertDatabaseHas('contacts', [
            'contactable_type' => 'user', 'contactable_id' => $user->id,
            'value' => 'second-account-contact@example.test', 'is_primary' => false,
        ]);
        $this->assertSame(1, $user->contacts()->where('is_primary', true)->count());
    }

    public function test_canonical_identity_can_read_and_switch_alias_contact_but_not_duplicate_it(): void
    {
        $canonical = User::factory()->create();
        $alias = User::factory()->create([
            'canonical_user_id' => $canonical->id,
        ]);
        $oldPrimary = $canonical->contacts()->create([
            'type' => ContactTypeEnum::PHONE,
            'value' => '+79990000001',
            'is_primary' => true,
            'verified_at' => now(),
        ]);
        $newPrimary = $alias->contacts()->create([
            'type' => ContactTypeEnum::EMAIL,
            'value' => 'alias-primary@example.test',
            'is_primary' => false,
            'verified_at' => now(),
        ]);

        $response = $this->actingAs($canonical)
            ->patch(route('account.contacts.primary', $newPrimary));

        $response->assertRedirect(route('account.contacts'));
        $response->assertSessionHas('status', 'Основной контакт обновлен.');
        $this->assertFalse($oldPrimary->fresh()->is_primary);
        $this->assertTrue($newPrimary->fresh()->is_primary);
        $this->assertSame(1, $canonical->identityContactsQuery()->where('is_primary', true)->count());
        $this->get(route('account.contacts'))->assertOk()
            ->assertSee($newPrimary->value)->assertSee('Подтверждён');
        $this->post(route('account.contacts.store'), [
            'type' => ContactTypeEnum::EMAIL->value, 'value' => $newPrimary->value,
        ])->assertRedirect(route('account.contacts'))->assertSessionHas('error');
        $this->assertDatabaseCount('contacts', 2);
    }

    public function test_user_can_switch_primary_contact(): void
    {
        $user = User::factory()->create([
            'username' => 'switch_primary_contact_user',
            'password' => 'password',
            'registration_channel' => UserRegistrationChannelEnum::SEED,
            'system_role' => UserSystemRoleEnum::USER,
            'status' => UserStatusEnum::CONFIRMED,
        ]);
        $oldPrimary = $user->contacts()->create([
            'type' => ContactTypeEnum::EMAIL,
            'value' => 'old-primary@example.test',
            'is_primary' => true,
            'verified_at' => now(),
        ]);
        $newPrimary = $user->contacts()->create([
            'type' => ContactTypeEnum::EMAIL,
            'value' => 'new-primary@example.test',
            'is_primary' => false,
            'verified_at' => now(),
        ]);

        $this->actingAs($user)->get(route('account.contacts'))->assertOk()
            ->assertSee(route('account.contacts.primary', $newPrimary), false);
        $response = $this->actingAs($user)
            ->patch(route('account.contacts.primary', $newPrimary));

        $response->assertRedirect(route('account.contacts'));
        $response->assertSessionHas('status', 'Основной контакт обновлен.');
        $this->assertFalse($oldPrimary->fresh()->is_primary);
        $this->assertTrue($newPrimary->fresh()->is_primary);
        $this->assertSame(1, $user->contacts()->where('is_primary', true)->count());
    }

    public function test_foreign_contacts_cannot_be_changed_deleted_or_verified(): void
    {
        config()->set('mail.default', 'smtp');
        Mail::fake();
        $owner = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
        $intruder = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
        $contact = $owner->contacts()->create([
            'type' => ContactTypeEnum::EMAIL,
            'value' => 'owner@example.test',
            'is_primary' => false,
        ]);

        $this->actingAs($intruder)->patch(route('account.contacts.primary', $contact))->assertNotFound();
        $this->post(route('account.contacts.verification.store', $contact))->assertNotFound();
        $this->assertDatabaseCount('contact_verifications', 0);
        Mail::assertNothingSent();

        $verification = $contact->verifications()->create([
            'channel' => ContactVerificationChannelEnum::EMAIL,
            'status' => ContactVerificationStatusEnum::PENDING,
            'code_hash' => Hash::make('123456'),
            'sent_to' => $contact->value,
            'attempts_count' => 0,
            'max_attempts' => 5,
            'expires_at' => now()->addMinutes(15),
        ]);
        $this->post(route('account.contacts.verification.confirm', $contact), ['code' => '123456'])
            ->assertNotFound();
        $this->delete(route('account.contacts.destroy', $contact))->assertNotFound();
        $this->assertNotSoftDeleted('contacts', ['id' => $contact->id]);
        $this->assertFalse((bool) $contact->fresh()->is_primary);
        $this->assertNull($contact->fresh()->verified_at);
        $this->assertDatabaseHas('contact_verifications', [
            'id' => $verification->id,
            'status' => ContactVerificationStatusEnum::PENDING->value,
            'attempts_count' => 0,
        ]);
    }

    public function test_email_code_delivery_cooldown_and_resend_lifecycle(): void
    {
        config()->set('mail.default', 'smtp');
        Mail::fake();

        $user = User::factory()->create([
            'username' => 'verify_contact_user',
            'password' => 'password',
            'registration_channel' => UserRegistrationChannelEnum::SEED,
            'system_role' => UserSystemRoleEnum::USER,
            'status' => UserStatusEnum::CONFIRMED,
        ]);

        $contact = $user->contacts()->create([
            'type' => ContactTypeEnum::EMAIL,
            'value' => 'verify-contact@example.test',
        ]);

        $response = $this->actingAs($user)
            ->post(route('account.contacts.verification.store', $contact));

        $response->assertRedirect(route('account.contacts'));
        $this->assertDatabaseHas('contact_verifications', [
            'contact_id' => $contact->id,
            'channel' => ContactVerificationChannelEnum::EMAIL->value,
            'status' => ContactVerificationStatusEnum::PENDING->value,
            'sent_to' => 'verify-contact@example.test',
            'attempts_count' => 0,
            'max_attempts' => 5,
        ]);
        Mail::assertSent(ContactVerificationCodeMail::class, function (ContactVerificationCodeMail $mail) use ($contact): bool {
            return $mail->verification->contact_id === $contact->id
                && $mail->code !== '';
        });

        $this->post(route('account.contacts.verification.store', $contact))
            ->assertRedirect(route('account.contacts'))
            ->assertSessionHas('contactVerificationCooldownSeconds');
        $this->assertDatabaseCount('contact_verifications', 1);
        Mail::assertSent(ContactVerificationCodeMail::class, 1);

        $first = $contact->verifications()->sole();
        $first->forceFill(['created_at' => now()->subSeconds(61), 'updated_at' => now()->subSeconds(61)])->save();
        $this->post(route('account.contacts.verification.store', $contact))
            ->assertRedirect(route('account.contacts'));
        $this->assertDatabaseHas('contact_verifications', [
            'id' => $first->id, 'status' => ContactVerificationStatusEnum::CANCELLED->value,
        ]);
        $this->assertDatabaseHas('contact_verifications', [
            'contact_id' => $contact->id, 'status' => ContactVerificationStatusEnum::PENDING->value,
        ]);
        $this->assertSame(2, $contact->verifications()->count());
        Mail::assertSent(ContactVerificationCodeMail::class, 2);
    }

    public function test_user_cannot_start_verification_for_unsupported_contact_type(): void
    {
        config()->set('mail.default', 'smtp');
        Mail::fake();

        $user = User::factory()->create([
            'username' => 'unsupported_contact_user',
            'password' => 'password',
            'registration_channel' => UserRegistrationChannelEnum::SEED,
            'system_role' => UserSystemRoleEnum::USER,
            'status' => UserStatusEnum::CONFIRMED,
        ]);

        $contact = $user->contacts()->create([
            'type' => ContactTypeEnum::PHONE,
            'value' => '+79990000000',
        ]);

        $response = $this->actingAs($user)
            ->post(route('account.contacts.verification.store', $contact));

        $response->assertRedirect(route('account.contacts'));
        $response->assertSessionHas('error', 'Для этого типа контакта подтверждение пока не реализовано.');
        $this->assertDatabaseCount('contact_verifications', 0);
        Mail::assertNothingSent();
    }

    public function test_user_can_confirm_email_contact_verification_with_code(): void
    {
        $user = User::factory()->create([
            'username' => 'confirm_contact_user',
            'password' => 'password',
            'registration_channel' => UserRegistrationChannelEnum::SEED,
            'system_role' => UserSystemRoleEnum::USER,
            'status' => UserStatusEnum::CONFIRMED,
        ]);

        $contact = $user->contacts()->create([
            'type' => ContactTypeEnum::EMAIL,
            'value' => 'confirm@example.test',
        ]);

        $verification = $contact->verifications()->create([
            'channel' => ContactVerificationChannelEnum::EMAIL,
            'status' => ContactVerificationStatusEnum::PENDING,
            'code_hash' => Hash::make('123456'),
            'sent_to' => 'confirm@example.test',
            'attempts_count' => 0,
            'max_attempts' => 5,
            'expires_at' => now()->addMinutes(15),
        ]);

        $response = $this->actingAs($user)
            ->post(route('account.contacts.verification.confirm', $contact), [
                'code' => '123456',
            ]);

        $response->assertRedirect(route('account.contacts'));
        $response->assertSessionHas('status', 'Контакт подтвержден.');
        $this->assertDatabaseHas('contact_verifications', [
            'id' => $verification->id,
            'status' => ContactVerificationStatusEnum::CONFIRMED->value,
            'attempts_count' => 0,
        ]);
        $this->assertNotNull($verification->fresh()->verified_at);
        $this->assertNotNull($contact->fresh()->verified_at);
    }

    public function test_wrong_email_code_increments_attempts_and_locks_at_limit(): void
    {
        $user = User::factory()->create([
            'username' => 'wrong_code_contact_user',
            'password' => 'password',
            'registration_channel' => UserRegistrationChannelEnum::SEED,
            'system_role' => UserSystemRoleEnum::USER,
            'status' => UserStatusEnum::CONFIRMED,
        ]);

        $contact = $user->contacts()->create([
            'type' => ContactTypeEnum::EMAIL,
            'value' => 'wrong-code@example.test',
        ]);

        $verification = $contact->verifications()->create([
            'channel' => ContactVerificationChannelEnum::EMAIL,
            'status' => ContactVerificationStatusEnum::PENDING,
            'code_hash' => Hash::make('123456'),
            'sent_to' => 'wrong-code@example.test',
            'attempts_count' => 0,
            'max_attempts' => 5,
            'expires_at' => now()->addMinutes(15),
        ]);

        $response = $this->actingAs($user)
            ->post(route('account.contacts.verification.confirm', $contact), [
                'code' => '654321',
            ]);

        $response->assertRedirect(route('account.contacts'));
        $response->assertSessionHas('error', 'Неверный код. Осталось попыток: 4.');
        $this->assertDatabaseHas('contact_verifications', [
            'id' => $verification->id,
            'status' => ContactVerificationStatusEnum::PENDING->value,
            'attempts_count' => 1,
        ]);
        $this->assertNull($contact->fresh()->verified_at);

        for ($attempt = 2; $attempt <= 5; $attempt++) {
            $this->post(route('account.contacts.verification.confirm', $contact), ['code' => '654321'])
                ->assertRedirect(route('account.contacts'));
            $this->assertDatabaseHas('contact_verifications', [
                'id' => $verification->id, 'attempts_count' => $attempt,
                'status' => ($attempt === 5 ? ContactVerificationStatusEnum::FAILED : ContactVerificationStatusEnum::PENDING)->value,
            ]);
            $this->assertNull($contact->fresh()->verified_at);
        }
        $this->assertNotNull($verification->fresh()->failed_at);
    }

    public function test_expired_contact_verification_code_marks_expired(): void
    {
        $user = User::factory()->create([
            'username' => 'expired_code_contact_user',
            'password' => 'password',
            'registration_channel' => UserRegistrationChannelEnum::SEED,
            'system_role' => UserSystemRoleEnum::USER,
            'status' => UserStatusEnum::CONFIRMED,
        ]);

        $contact = $user->contacts()->create([
            'type' => ContactTypeEnum::EMAIL,
            'value' => 'expired-code@example.test',
        ]);

        $verification = $contact->verifications()->create([
            'channel' => ContactVerificationChannelEnum::EMAIL,
            'status' => ContactVerificationStatusEnum::PENDING,
            'code_hash' => Hash::make('123456'),
            'sent_to' => 'expired-code@example.test',
            'attempts_count' => 0,
            'max_attempts' => 5,
            'expires_at' => now()->subMinute(),
        ]);

        $response = $this->actingAs($user)
            ->post(route('account.contacts.verification.confirm', $contact), [
                'code' => '123456',
            ]);

        $response->assertRedirect(route('account.contacts'));
        $response->assertSessionHas('error', 'Срок действия кода истек. Запросите новый код.');
        $this->assertDatabaseHas('contact_verifications', [
            'id' => $verification->id,
            'status' => ContactVerificationStatusEnum::EXPIRED->value,
        ]);
        $this->assertNull($contact->fresh()->verified_at);
    }

    public function test_contact_deletion_revokes_verification_and_restores_same_record(): void
    {
        $user = User::factory()->create([
            'username' => 'delete_contact_user',
            'password' => 'password',
            'registration_channel' => UserRegistrationChannelEnum::SEED,
            'system_role' => UserSystemRoleEnum::USER,
            'status' => UserStatusEnum::CONFIRMED,
        ]);

        $primary = $user->contacts()->create([
            'type' => ContactTypeEnum::EMAIL,
            'value' => 'primary-delete@example.test',
            'is_primary' => true,
            'verified_at' => now(),
        ]);

        $contact = $user->contacts()->create([
            'type' => ContactTypeEnum::EMAIL,
            'value' => 'secondary-delete@example.test',
            'is_primary' => false,
            'is_public' => true,
            'verified_at' => now(),
        ]);

        $pendingVerification = $contact->verifications()->create([
            'channel' => ContactVerificationChannelEnum::EMAIL,
            'status' => ContactVerificationStatusEnum::PENDING,
            'code_hash' => Hash::make('123456'),
            'sent_to' => 'secondary-delete@example.test',
            'expires_at' => now()->addMinutes(15),
        ]);

        $response = $this->actingAs($user)
            ->delete(route('account.contacts.destroy', $contact));

        $response->assertRedirect(route('account.contacts'));
        $response->assertSessionHas('status', 'Контакт удален.');
        $this->assertSoftDeleted('contacts', [
            'id' => $contact->id,
        ]);
        $deletedContact = $user->contacts()->withTrashed()->find($contact->id);
        $this->assertTrue($deletedContact->trashed());
        $this->assertNull($deletedContact->verified_at);
        $this->assertFalse($deletedContact->is_public);
        $this->assertDatabaseHas('contact_verifications', [
            'id' => $pendingVerification->id,
            'status' => ContactVerificationStatusEnum::CANCELLED->value,
        ]);
        $this->assertSame(1, $user->contacts()->count());

        $this->delete(route('account.contacts.destroy', $primary))
            ->assertRedirect(route('account.contacts'))->assertSessionHas('error');
        $this->assertNotSoftDeleted('contacts', ['id' => $primary->id]);

        $this->post(route('account.contacts.store'), [
            'type' => ContactTypeEnum::EMAIL->value, 'value' => $contact->value,
        ])->assertRedirect(route('account.contacts'));
        $this->assertDatabaseHas('contacts', [
            'id' => $contact->id, 'verified_at' => null, 'deleted_at' => null, 'is_public' => false,
        ]);
        $this->assertSame(2, $user->contacts()->count());
        $this->assertSame(0, $user->contacts()->onlyTrashed()->count());
    }

}
