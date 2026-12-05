<?php

namespace Tests\Feature\Invitation;

use App\Modules\Contact\Domain\Enums\ContactTypeEnum;
use App\Modules\Contract\Domain\Models\ContractMembership;
use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Enums\UserSystemRoleEnum;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Invitation\Application\Services\AccountInvitationManager;
use App\Modules\Invitation\Domain\Models\AccountInvitation;
use App\Modules\Invitation\Presentation\Mail\AccountInvitationMail;
use App\Modules\Invitation\Presentation\Mail\AccountInvitationAcceptedMail;
use Illuminate\Support\Facades\Hash;
use App\Modules\Venue\Application\UseCases\SubmitVenueOwnershipClaimHandler;
use App\Modules\Venue\Application\UseCases\ReviewVenueOwnershipClaimHandler;
use App\Modules\Venue\Domain\Models\Venue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

final class AccountInvitationWorkflowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('mail.default', 'smtp');
        config()->set('features.venue_rental.rental_flow', true);
        Mail::fake();
    }

    private function invite(string $email = 'invitee@example.test', string $role = 'owner'): array
    {
        $issuer = User::factory()->create([
            'system_role' => UserSystemRoleEnum::SUPERADMIN,
            'status' => UserStatusEnum::CONFIRMED,
        ]);
        $venue = Venue::factory()->create();
        [$invitation, $url] = app(AccountInvitationManager::class)->create(
            $issuer, $email, 'venue', $venue->id, $role, 'Приглашение в зал',
            'Присоединяйтесь к команде площадки.', 7,
        );
        $token = basename(parse_url($url, PHP_URL_PATH));
        return [$issuer, $venue, $invitation, $token];
    }

    /** Submit the same revision binding as the real browser form. */
    private function postInvitation(string $uri, array $data = [])
    {
        $token = session()->get('account_invitation_token');
        $invitation = is_string($token)
            ? AccountInvitation::query()->where('token_hash', hash('sha256', $token))->first()
            : null;
        if ($invitation !== null && ! array_key_exists('invitation_form_key', $data)) {
            $data['invitation_form_key'] = app(\App\Modules\Invitation\Presentation\Http\Support\InvitationIntentSession::class)
                ->formKey($invitation);
        }

        return $this->post($uri, $data);
    }

    public function test_acceptance_and_registration_require_current_rendered_revision(): void
    {
        [, , $first, $firstToken] = $this->invite('stale-first@example.test');
        [, , $second, $secondToken] = $this->invite('stale-second@example.test');
        $intents = app(\App\Modules\Invitation\Presentation\Http\Support\InvitationIntentSession::class);
        $stale = $intents->formKey($first);
        $this->get(route('account-invitations.show', $firstToken))->assertRedirect();
        $this->get(route('account-invitations.show', $secondToken))->assertRedirect();

        $this->post(route('account-invitations.interest'))->assertStatus(409);
        $this->post(route('account-invitations.register'), ['invitation_form_key' => $stale])
            ->assertStatus(409);
        $user = User::factory()->create(['status' => UserStatusEnum::UNCONFIRMED]);
        $this->actingAs($user)->post(route('account-invitations.accept'), ['accept_invitation' => '1'])
            ->assertStatus(409);
        $this->post(route('account-invitations.accept'), [
            'accept_invitation' => '1', 'invitation_form_key' => $stale,
        ])->assertStatus(409);
        $this->assertNull($first->fresh()->accepted_user_id);
        $this->assertNull($second->fresh()->accepted_user_id);
        $this->assertFalse($user->hasVerifiedPrimaryContact());
    }

    public function test_view_only_tracks_open_and_never_verifies_contact(): void
    {
        [, , $invitation, $token] = $this->invite();
        Mail::assertSent(AccountInvitationMail::class);
        $this->followingRedirects()->get(route('account-invitations.show', $token))->assertOk()
            ->assertSee('Приглашение в зал');

        $invitation->refresh();
        $this->assertSame('viewed', $invitation->progress);
        $this->assertNull($invitation->accepted_user_id);
        $this->assertNull($invitation->contact_verified_at);
        $this->assertDatabaseCount('contacts', 0);
        $this->assertSame(1, $invitation->views_count);
        $this->assertNotSame($token, $invitation->token_hash);
    }

    public function test_guest_decline_intent_does_not_mutate_record_and_can_resume_after_identity_proof(): void
    {
        [, , $invitation, $token] = $this->invite();
        $intents = app(\App\Modules\Invitation\Presentation\Http\Support\InvitationIntentSession::class);
        $key = $intents->formKey($invitation);
        $this->get(route('account-invitations.show', $token))->assertRedirect();
        $this->post(route('account-invitations.decline'), ['invitation_form_key' => $key])
            ->assertRedirect(route('account-invitations.continue'));
        $this->get(route('account-invitations.continue'))->assertOk()->assertSee('Ваш выбор сохранён.');
        $this->assertSame('pending', $invitation->fresh()->status);
        $this->assertNull($invitation->fresh()->accepted_user_id);
        $this->assertDatabaseCount('contacts', 0);

        $recipient = User::factory()->create(['status' => UserStatusEnum::UNCONFIRMED]);
        $contact = app(\App\Modules\Contact\Application\UseCases\CreateContactForUserHandler::class)->handle(
            $recipient, new \App\Modules\Contact\Application\DTO\CreateContactDTO(
                ContactTypeEnum::EMAIL, $invitation->contact_value,
            ),
        );
        $contact->forceFill(['verified_at' => now()])->save();
        $this->actingAs($recipient)->get(route('account-invitations.continue'))->assertOk();
        $this->assertSame('pending', $invitation->fresh()->status);
        $this->post(route('account-invitations.decline'), ['invitation_form_key' => $key])->assertRedirect();
        $this->get(route('account-invitations.continue'))->assertOk()->assertSee('Приглашение отклонено');
        $this->assertSame('declined', $invitation->fresh()->status);
        $this->assertNull($invitation->fresh()->contact_verified_at);
        $this->assertNull($invitation->fresh()->granted_membership_id);
        $this->post(route('account-invitations.undo-decline'), ['invitation_form_key' => $key])->assertRedirect();
        $this->assertSame('pending', $invitation->fresh()->status);
    }

    public function test_switching_invitation_rejects_stale_form_and_does_not_reuse_decline_intent(): void
    {
        [, , $first, $firstToken] = $this->invite('first@example.test');
        [, , $second, $secondToken] = $this->invite('second@example.test');
        $intents = app(\App\Modules\Invitation\Presentation\Http\Support\InvitationIntentSession::class);
        $key = $intents->formKey($first);
        $this->get(route('account-invitations.show', $firstToken))->assertRedirect();
        $this->post(route('account-invitations.decline'), ['invitation_form_key' => $key])->assertRedirect();
        $this->get(route('account-invitations.show', $secondToken))->assertRedirect();
        $this->post(route('account-invitations.decline'), ['invitation_form_key' => $key])->assertStatus(409);
        $this->get(route('account-invitations.continue'))->assertOk()->assertDontSee('Ваш выбор сохранён.');
        $this->assertSame('pending', $first->fresh()->status);
        $this->assertSame('pending', $second->fresh()->status);
    }

    public function test_interest_requires_post_and_does_not_accept_or_verify_invitation(): void
    {
        [, , $invitation, $token] = $this->invite();
        $this->followingRedirects()->get(route('account-invitations.show', $token))->assertOk();
        $this->assertNull($invitation->fresh()->interested_at);
        // The public PageBuilder GET fallback resolves unknown pages to 404.
        $this->get(route('account-invitations.interest'))->assertNotFound();
        $this->assertSame(['POST'], app('router')->getRoutes()
            ->getByName('account-invitations.interest')->methods());
        $this->assertNull($invitation->fresh()->interested_at);

        $this->postInvitation(route('account-invitations.interest'))->assertRedirect(route('account-invitations.continue'));
        $invitation->refresh();
        $this->assertNotNull($invitation->interested_at);
        $this->assertSame('Заинтересован', $invitation->invitationStatusLabel());
        $this->assertSame('interested', $invitation->progress);
        $this->assertNull($invitation->accepted_user_id);
        $this->assertNull($invitation->contact_verified_at);
        $this->assertDatabaseCount('contacts', 0);
        $firstInterest = $invitation->interested_at->toIso8601String();

        $this->travel(1)->minutes();
        $this->postInvitation(route('account-invitations.interest'))->assertRedirect(route('account-invitations.continue'));
        $this->get(route('account-invitations.continue'))->assertOk();
        $this->assertSame($firstInterest, $invitation->fresh()->interested_at->toIso8601String());
        $this->assertSame(1, $invitation->events()->where('event', 'interested')->count());
        $this->assertSame('interested', $invitation->fresh()->progress);
    }

    public function test_expired_or_revoked_invitation_does_not_record_interest(): void
    {
        [$issuer, , $revoked, $revokedToken] = $this->invite('revoked-interest@example.test');
        app(AccountInvitationManager::class)->revoke($revoked, $issuer);
        $this->get(route('account-invitations.show', $revokedToken))->assertRedirect();
        $this->postInvitation(route('account-invitations.interest'))->assertRedirect(route('account-invitations.continue'));
        $this->assertNull($revoked->fresh()->interested_at);
        $this->assertFalse($revoked->events()->where('event', 'interested')->exists());

        [, , $expired, $expiredToken] = $this->invite('expired-interest@example.test');
        $this->travel(8)->days();
        $this->get(route('account-invitations.show', $expiredToken))->assertRedirect();
        $this->postInvitation(route('account-invitations.interest'))->assertRedirect(route('account-invitations.continue'));
        $this->assertNull($expired->fresh()->interested_at);
        $this->assertFalse($expired->events()->where('event', 'interested')->exists());
    }

    public function test_rotated_invitation_cannot_record_interest_from_stale_revision(): void
    {
        [$issuer, , $invitation, $token] = $this->invite();
        $manager = app(AccountInvitationManager::class);
        $stale = clone $invitation;
        $this->get(route('account-invitations.show', $token))->assertRedirect();
        $manager->renew($invitation, $issuer, 14);
        $this->assertFalse($manager->markInterested($stale));
        $this->postInvitation(route('account-invitations.interest'))->assertNotFound();
        $this->assertNull($invitation->fresh()->interested_at);
        $this->assertFalse($invitation->events()->where('event', 'interested')->exists());
    }

    public function test_invitation_shows_proposed_username_after_explicit_interest_and_ignores_inactive_custom_value(): void
    {
        [, , $invitation, $token] = $this->invite('bookingdesk99@example.test');
        $this->followingRedirects()->get(route('account-invitations.show', $token))->assertOk()
            ->assertSee('Вы получили приглашение')->assertDontSee('inv-proposed-username');
        $this->postInvitation(route('account-invitations.interest'))->assertRedirect();
        $this->get(route('account-invitations.continue'))->assertOk()
            ->assertSee('bookingdesk')->assertSee('inv-proposed-username');
        $this->assertNull($invitation->fresh()->accepted_user_id);
        $this->postInvitation(route('account-invitations.register'), [
            'proposed_username' => 'bookingdesk',
            'username' => 'ignored_custom',
            'password' => 'SafePass#2026',
            'password_confirmation' => 'SafePass#2026',
            'privacy_consent' => '1',
            'accept_invitation' => '1',
        ])->assertRedirect(route('account-invitations.continue'));
        $this->assertSame('bookingdesk', User::findOrFail($invitation->fresh()->accepted_user_id)->username);
    }

    public function test_stale_username_suggestion_requires_confirmation_of_new_value(): void
    {
        [, , $invitation, $token] = $this->invite('bookingdesk99@example.test');
        $this->get(route('account-invitations.show', $token))->assertRedirect();
        $this->postInvitation(route('account-invitations.interest'))->assertRedirect();
        User::factory()->create(['username' => 'bookingdesk']);
        $this->postInvitation(route('account-invitations.register'), [
            'proposed_username' => 'bookingdesk',
            'password' => 'SafePass#2026',
            'password_confirmation' => 'SafePass#2026',
            'privacy_consent' => '1',
            'accept_invitation' => '1',
        ])->assertRedirect(route('account-invitations.continue'))->assertSessionHasErrors('username');
        $this->assertNull($invitation->fresh()->accepted_user_id);
        $this->get(route('account-invitations.continue'))->assertOk()->assertSee('bookingdesk777');
        $this->postInvitation(route('account-invitations.register'), [
            'proposed_username' => 'bookingdesk777',
            'custom_username' => '1',
            'username' => 'my_booking_login',
            'password' => 'SafePass#2026',
            'password_confirmation' => 'SafePass#2026',
            'privacy_consent' => '1',
            'accept_invitation' => '1',
        ])->assertRedirect(route('account-invitations.continue'));
        $this->assertSame('my_booking_login', User::findOrFail($invitation->fresh()->accepted_user_id)->username);
    }

    public function test_system_password_is_generated_hashed_and_delivered_only_to_verified_invited_email(): void
    {
        [, , $invitation, $token] = $this->invite('systemdesk99@example.test');
        $this->get(route('account-invitations.show', $token))->assertRedirect();
        $this->postInvitation(route('account-invitations.interest'))->assertRedirect();
        $this->postInvitation(route('account-invitations.register'), [
            'proposed_username' => 'systemdesk',
            'password' => 'ignored-invalid-password',
            'privacy_consent' => '1',
            'accept_invitation' => '1',
        ])->assertRedirect(route('account-invitations.continue'));
        $user = User::findOrFail($invitation->fresh()->accepted_user_id);
        $this->assertTrue((bool) $user->is_temporary_password);
        $this->assertTrue($user->hasVerifiedPrimaryContact());
        $mail = Mail::sent(AccountInvitationAcceptedMail::class)->sole();
        $this->assertTrue($mail->hasTo('systemdesk99@example.test'));
        $this->assertNotNull($mail->generatedPassword);
        $this->assertTrue(Hash::check($mail->generatedPassword, $user->password));
        $this->assertNotSame($mail->generatedPassword, $user->password);
        $this->assertStringNotContainsString($mail->generatedPassword, $invitation->events()->get()->toJson());
        $this->assertAuthenticatedAs($user);
    }

    public function test_custom_password_is_never_included_in_acceptance_mail(): void
    {
        [, , $invitation, $token] = $this->invite('customdesk@example.test');
        $this->get(route('account-invitations.show', $token))->assertRedirect();
        $this->postInvitation(route('account-invitations.interest'))->assertRedirect();
        $data = ['proposed_username' => 'customdesk', 'custom_password' => '1',
            'password' => 'SafePass#2026', 'password_confirmation' => 'wrong',
            'privacy_consent' => '1', 'accept_invitation' => '1'];
        $this->postInvitation(route('account-invitations.register'), $data)->assertSessionHasErrors('password');
        $this->assertNull($invitation->fresh()->accepted_user_id);
        $data['password_confirmation'] = $data['password'];
        $this->postInvitation(route('account-invitations.register'), $data)->assertRedirect(route('account-invitations.continue'));
        $user = User::findOrFail($invitation->fresh()->accepted_user_id);
        $this->assertFalse((bool) $user->is_temporary_password);
        $this->assertTrue(Hash::check($data['password'], $user->password));
        $this->assertNull(Mail::sent(AccountInvitationAcceptedMail::class)->sole()->generatedPassword);
    }

    public function test_non_delivering_mailer_does_not_log_system_password_or_undo_acceptance(): void
    {
        [, , $invitation, $token] = $this->invite('failuredesk@example.test');
        config()->set('mail.default', 'log');
        $this->get(route('account-invitations.show', $token))->assertRedirect();
        $this->postInvitation(route('account-invitations.register'), [
            'proposed_username' => 'failuredesk',
            'privacy_consent' => '1',
            'accept_invitation' => '1',
        ])->assertRedirect(route('account-invitations.continue'))->assertSessionHas('warning');
        $this->assertNotNull($invitation->fresh()->accepted_user_id);
        $this->assertTrue($invitation->events()->where('event', 'acceptance_mail_failed')->exists());
        Mail::assertNotSent(AccountInvitationAcceptedMail::class);
    }

    public function test_registration_explicitly_verifies_invited_email_but_does_not_grant_ownership(): void
    {
        [$issuer, $venue, $invitation, $token] = $this->invite();

        $this->get(route('account-invitations.show', $token))->assertRedirect(route('account-invitations.continue'));
        $this->postInvitation(route('account-invitations.register'), [
            'username' => 'venue_invitee',
            'password' => 'SafePass#2026',
            'password_confirmation' => 'SafePass#2026',
            'privacy_consent' => '1',
            'accept_invitation' => '1',
        ])->assertRedirect(route('account-invitations.continue'));

        $invitation->refresh();
        $user = User::findOrFail($invitation->accepted_user_id);
        $this->assertSame(UserStatusEnum::UNCONFIRMED, $user->status);
        $this->assertSame('awaiting_ownership', $invitation->progress);
        $this->assertNotNull($invitation->contact_verified_at);
        $this->assertNotNull($invitation->registered_at);
        $this->assertDatabaseHas('contacts', [
            'contactable_type' => 'user',
            'contactable_id' => $user->id,
            'type' => ContactTypeEnum::EMAIL->value,
            'value' => 'invitee@example.test',
            'is_primary' => true,
        ]);
        $this->assertTrue($user->hasVerifiedPrimaryContact());
        $this->assertSame(0, ContractMembership::query()
            ->where('scope_type', 'venue')->where('scope_id', $venue->id)
            ->where('access_level', 'owner')->count());

        // Verified primary contact is enough to start the existing
        // independently moderated ownership-claim workflow.
        $claim = app(SubmitVenueOwnershipClaimHandler::class)->handle(
            $venue, $user, 'Я уполномоченный представитель площадки и подтверждаю владение.',
        );
        $this->assertSame($user->id, $claim->applicant_user_id);
        app(ReviewVenueOwnershipClaimHandler::class)->approve($claim, $issuer, 'Документы проверены');
        $this->assertSame('completed', $invitation->fresh()->status);
    }

    public function test_verified_existing_recipient_resumes_saved_acceptance_only_by_post(): void
    {
        [, , $invitation, $token] = $this->invite('verified-resume@example.test');
        $user = User::factory()->create(['status' => UserStatusEnum::UNCONFIRMED]);
        $contact = app(\App\Modules\Contact\Application\UseCases\CreateContactForUserHandler::class)->handle(
            $user, new \App\Modules\Contact\Application\DTO\CreateContactDTO(ContactTypeEnum::EMAIL, $invitation->contact_value),
        );
        $contact->forceFill(['verified_at' => now()])->save();
        $this->get(route('account-invitations.show', $token))->assertRedirect();
        $this->postInvitation(route('account-invitations.interest'))->assertRedirect();
        $this->actingAs($user)->get(route('account-invitations.continue'))->assertOk()
            ->assertSee('name="automatic" value="1"', false);
        $this->assertNull($invitation->fresh()->accepted_user_id);
        $this->postInvitation(route('account-invitations.accept'), [
            'accept_invitation' => '1', 'automatic' => '1',
        ])->assertRedirect(route('account-invitations.continue'));
        $this->assertSame($user->id, $invitation->fresh()->accepted_user_id);
        $this->assertNotNull($invitation->fresh()->accepted_at);
        $this->assertSame(1, $invitation->events()->where('event', 'accepted')->count());
        $this->assertDatabaseCount('contacts', 1);
    }

    public function test_automatic_acceptance_never_claims_an_unverified_contact(): void
    {
        [, , $invitation, $token] = $this->invite('auto-unverified@example.test');
        $user = User::factory()->create(['status' => UserStatusEnum::UNCONFIRMED]);
        $this->actingAs($user)->get(route('account-invitations.show', $token))->assertRedirect();
        $this->postInvitation(route('account-invitations.interest'))->assertRedirect();
        $this->postInvitation(route('account-invitations.accept'), [
            'accept_invitation' => '1', 'automatic' => '1',
        ])->assertForbidden();
        $this->assertNull($invitation->fresh()->accepted_user_id);
        $this->assertFalse($user->hasVerifiedPrimaryContact());
    }

    public function test_an_existing_user_must_explicitly_accept_before_email_is_verified(): void
    {
        [, , $invitation, $token] = $this->invite('existing@example.test');
        $user = User::factory()->create(['status' => UserStatusEnum::UNCONFIRMED]);
        $this->actingAs($user)->get(route('account-invitations.show', $token))
            ->assertRedirect(route('account-invitations.continue'));
        $this->get(route('account-invitations.continue'))->assertOk();
        $this->assertFalse($user->hasVerifiedPrimaryContact());

        $this->postInvitation(route('account-invitations.accept'), [
            'accept_invitation' => '1',
        ])->assertRedirect(route('account-invitations.continue'));

        $this->assertTrue($user->hasVerifiedPrimaryContact());
        $this->assertSame($user->id, $invitation->fresh()->accepted_user_id);
        $originalHash = $user->password;
        $this->postInvitation(route('account-invitations.accept'), ['accept_invitation' => '1'])->assertRedirect();
        $this->assertSame($originalHash, $user->fresh()->password);
        $this->assertNull(Mail::sent(AccountInvitationAcceptedMail::class)->sole()->generatedPassword);
    }

    public function test_second_identity_cannot_accept_claimed_link(): void
    {
        [, , $invitation, $token] = $this->invite();
        $one = User::factory()->create(['status' => UserStatusEnum::UNCONFIRMED]);
        $two = User::factory()->create(['status' => UserStatusEnum::UNCONFIRMED]);
        $this->get(route('account-invitations.show', $token));
        $this->actingAs($one)->postInvitation(route('account-invitations.accept'), [
            'accept_invitation' => '1',
        ])->assertRedirect();
        $this->actingAs($two)->postInvitation(route('account-invitations.accept'), [
            'accept_invitation' => '1',
        ])->assertForbidden();
        $this->assertSame($one->id, $invitation->fresh()->accepted_user_id);
        $this->assertFalse($two->hasVerifiedPrimaryContact());
    }

    public function test_link_rotation_invalidates_old_url(): void
    {
        [$issuer, , $invitation, $oldToken] = $this->invite();
        $newUrl = app(AccountInvitationManager::class)->renew($invitation, $issuer);
        $newToken = basename(parse_url($newUrl, PHP_URL_PATH));
        $this->assertNotSame($oldToken, $newToken);
        $this->get(route('account-invitations.show', $oldToken))->assertNotFound();
        $this->followingRedirects()->get(route('account-invitations.show', $newToken))->assertOk();
    }

    public function test_employee_role_waits_for_account_confirmation(): void
    {
        [, $venue, $invitation, $token] = $this->invite('staff@example.test', 'staff');
        $user = User::factory()->create(['status' => UserStatusEnum::UNCONFIRMED]);

        $this->get(route('account-invitations.show', $token));
        $this->actingAs($user)->postInvitation(route('account-invitations.accept'), [
            'accept_invitation' => '1',
        ])->assertRedirect();

        $this->assertSame('awaiting_account', $invitation->fresh()->progress);
        $this->assertDatabaseMissing('contract_memberships', [
            'scope_type' => 'venue', 'scope_id' => $venue->id, 'user_id' => $user->id,
        ]);

        $user->createProfile([
            'first_name' => 'Иван', 'last_name' => 'Сотрудник',
            'birth_date' => '1990-01-01', 'gender' => 'male',
        ]);
        $user->confirmAccount();
        $this->followingRedirects()->get(route('account-invitations.show', $token))->assertOk()
            ->assertSee('data-invitation-auto-resume', false);
        $this->assertSame('pending', $invitation->fresh()->status);
        $this->assertDatabaseMissing('contract_memberships', ['scope_id' => $venue->id, 'user_id' => $user->id]);
        $this->postInvitation(route('account-invitations.resume'), ['invitation_id' => $invitation->public_id])
            ->assertRedirect(route('account-invitations.continue'));
        $this->get(route('account-invitations.continue'))->assertOk();
        $this->assertSame('completed', $invitation->fresh()->status);
        $this->postInvitation(route('account-invitations.resume'), ['invitation_id' => $invitation->public_id])->assertRedirect();
        $this->assertSame(1, $invitation->events()->where('event', 'contract_linked')->count());
        $this->assertDatabaseHas('contract_memberships', [
            'scope_type' => 'venue', 'scope_id' => $venue->id,
            'user_id' => $user->id, 'access_level' => 'staff',
        ]);
    }

    public function test_account_confirmation_returns_to_accepted_invitation_without_grant_on_get(): void
    {
        [, $venue, $invitation, $token] = $this->invite('return@example.test', 'staff');
        $user = User::factory()->create(['status' => UserStatusEnum::UNCONFIRMED]);
        $this->actingAs($user)->get(route('account-invitations.show', $token))->assertRedirect();
        $this->postInvitation(route('account-invitations.accept'), ['accept_invitation' => '1'])->assertRedirect();
        $this->assertSame('awaiting_account', $invitation->fresh()->progress);

        $key = app(\App\Modules\Invitation\Presentation\Http\Support\InvitationIntentSession::class)->formKey($invitation);
        $this->post(route('account-invitations.confirmation'), ['invitation_form_key' => $key])
            ->assertRedirect(route('account.confirmation'));

        $this->post(route('account.confirmation.complete'), [
            'first_name' => 'Иван', 'last_name' => 'Сотрудник',
            'birth_date' => '1990-01-01', 'gender' => 'male',
        ])->assertRedirect(route('account-invitations.continue'));
        $this->get(route('account-invitations.continue'))->assertOk();
        $this->assertSame('pending', $invitation->fresh()->status);
        $this->assertDatabaseMissing('contract_memberships', ['scope_id' => $venue->id, 'user_id' => $user->id]);

        $this->postInvitation(route('account-invitations.resume'), [
            'invitation_id' => $invitation->public_id, 'invitation_form_key' => $key,
        ])->assertRedirect(route('account-invitations.continue'));
        $this->assertSame('completed', $invitation->fresh()->status);
        $this->assertSame(1, $invitation->events()->where('event', 'contract_linked')->count());
    }

    public function test_confirmation_continuation_rejects_another_identity_and_stale_form(): void
    {
        [, , $invitation, $token] = $this->invite('confirmation-scope@example.test', 'staff');
        $recipient = User::factory()->create(['status' => UserStatusEnum::UNCONFIRMED]);
        $outsider = User::factory()->create(['status' => UserStatusEnum::UNCONFIRMED]);
        $this->actingAs($recipient)->get(route('account-invitations.show', $token))->assertRedirect();
        $this->postInvitation(route('account-invitations.accept'), ['accept_invitation' => '1'])->assertRedirect();
        $key = app(\App\Modules\Invitation\Presentation\Http\Support\InvitationIntentSession::class)->formKey($invitation);
        $this->post(route('account-invitations.confirmation'), ['invitation_form_key' => 'stale'])->assertStatus(409);
        $this->actingAs($outsider)->post(route('account-invitations.confirmation'), [
            'invitation_form_key' => $key,
        ])->assertForbidden();
        $this->assertSame('pending', $invitation->fresh()->status);
    }

    public function test_resume_requires_prior_acceptance_matching_identity_and_current_invitation(): void
    {
        [, $venue, $invitation, $token] = $this->invite('resume@example.test', 'staff');
        $recipient = User::factory()->create(['status' => UserStatusEnum::UNCONFIRMED]);
        $outsider = User::factory()->create(['status' => UserStatusEnum::UNCONFIRMED]);
        $this->actingAs($recipient)->get(route('account-invitations.show', $token))->assertRedirect();
        $this->postInvitation(route('account-invitations.resume'), ['invitation_id' => $invitation->public_id])->assertForbidden();
        $this->assertNull($invitation->fresh()->accepted_user_id);
        $this->postInvitation(route('account-invitations.accept'), ['accept_invitation' => '1'])->assertRedirect();
        $this->postInvitation(route('account-invitations.resume'), ['invitation_id' => 'stale-form'])->assertStatus(409);
        $this->actingAs($outsider)->postInvitation(route('account-invitations.resume'), [
            'invitation_id' => $invitation->public_id,
        ])->assertForbidden();
        $this->assertSame($recipient->id, $invitation->fresh()->accepted_user_id);
        $this->assertDatabaseMissing('contract_memberships', ['scope_id' => $venue->id, 'user_id' => $recipient->id]);
        $this->assertFalse($outsider->hasVerifiedPrimaryContact());
    }

    public function test_revoked_issuer_authority_requires_explicit_review_and_preserves_acceptance(): void
    {
        [$issuer, $venue, $invitation, $token] = $this->invite('review-staff@example.test', 'staff');
        $user = User::factory()->create(['status' => UserStatusEnum::UNCONFIRMED]);
        $manager = app(AccountInvitationManager::class);
        $manager->accept($invitation, $user);
        $user->createProfile([
            'first_name' => 'Иван', 'last_name' => 'Сотрудник',
            'birth_date' => '1990-01-01', 'gender' => 'male',
        ]);
        $user->confirmAccount();
        $issuer->forceFill(['system_role' => UserSystemRoleEnum::USER])->save();

        $this->actingAs($user)->followingRedirects()->get(route('account-invitations.show', $token))->assertOk();
        $this->assertSame('awaiting_account', $invitation->fresh()->progress);
        $this->postInvitation(route('account-invitations.resume'), ['invitation_id' => $invitation->public_id])->assertRedirect();
        $this->get(route('account-invitations.continue'))->assertOk()->assertSee('Ожидается согласование полномочий');
        $this->assertSame('awaiting_authorization', $invitation->fresh()->progress);
        $this->assertSame($user->id, $invitation->fresh()->accepted_user_id);
        $this->assertTrue($user->fresh()->hasVerifiedPrimaryContact());
        $this->assertSame(1, $invitation->events()->where('event', 'awaiting_authorization')->count());
        $this->assertDatabaseMissing('contract_memberships', ['scope_id' => $venue->id, 'user_id' => $user->id]);

        try {
            $manager->approveCompletion($invitation, $issuer, 'Проверено основание назначения роли');
            $this->fail('Former issuer must not approve the role.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }

        // Regaining the role does not silently clear an existing review hold.
        $issuer->forceFill(['system_role' => UserSystemRoleEnum::SUPERADMIN])->save();
        $this->get(route('account-invitations.continue'))->assertOk();
        $this->assertSame('awaiting_authorization', $invitation->fresh()->progress);
        $reviewer = User::factory()->create([
            'system_role' => UserSystemRoleEnum::SUPERADMIN, 'status' => UserStatusEnum::CONFIRMED,
        ]);
        $manager->approveCompletion($invitation, $reviewer, 'Проверено основание назначения роли');
        $this->assertSame('completed', $invitation->fresh()->status);
        $this->assertSame($issuer->id, $invitation->fresh()->created_by_user_id);
        $this->assertDatabaseHas('contract_memberships', [
            'scope_type' => 'venue', 'scope_id' => $venue->id, 'user_id' => $user->id, 'access_level' => 'staff',
        ]);
        $event = $invitation->events()->where('event', 'authorization_reviewed')->sole();
        $this->assertSame($reviewer->id, $event->details['reviewer_id']);
        $this->assertSame($issuer->id, $event->details['issuer_id']);
        $this->assertSame('Проверено основание назначения роли', $event->details['reason']);
    }

    public function test_invitation_uses_saved_permission_snapshot_and_links_the_contract_once(): void
    {
        [, $venue, $invitation] = $this->invite('snapshot@example.test', 'manager');
        $this->assertSame(array_map(
            static fn ($permission) => $permission->value,
            \App\Modules\Contract\Domain\Enums\VenueMembershipAccessLevelEnum::MANAGER->defaultPermissions(),
        ), $invitation->proposed_permissions);
        // Model a previously agreed narrower proposal, not the current preset.
        $invitation->forceFill(['proposed_permissions' => ['view']])->save();
        $user = User::factory()->create(['status' => UserStatusEnum::UNCONFIRMED]);
        $manager = app(AccountInvitationManager::class);
        $manager->accept($invitation, $user);
        $user->createProfile([
            'first_name' => 'Иван', 'last_name' => 'Сотрудник',
            'birth_date' => '1990-01-01', 'gender' => 'male',
        ]);
        $user->confirmAccount();
        $record = $manager->advance($invitation->fresh(), $user);
        $this->assertSame('completed', $record->status);
        $membership = $record->grantedMembership;
        $this->assertNotNull($membership);
        $this->assertEquals($venue->id, $membership->scope_id);
        $this->assertSame(['view'], $membership->contract->permissions()->pluck('permission')->all());
        $manager->advance($record, $user);
        $this->assertSame(1, $record->events()->where('event', 'contract_linked')->count());
        $this->assertSame(1, ContractMembership::query()->where('scope_type', 'venue')
            ->where('scope_id', $venue->id)->where('user_id', $user->id)->count());
    }

    public function test_review_of_conflicting_existing_contract_does_not_report_success(): void
    {
        [$issuer, $venue, $invitation] = $this->invite('conflict-manager@example.test', 'manager');
        $user = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
        $user->createProfile([
            'first_name' => 'Иван', 'last_name' => 'Сотрудник',
            'birth_date' => '1990-01-01', 'gender' => 'male',
        ]);
        $membership = app(\App\Modules\Venue\Application\UseCases\ManageVenueMembershipHandler::class)->grant(
            $venue, $user, \App\Modules\Contract\Domain\Enums\VenueMembershipAccessLevelEnum::MANAGER,
            $issuer, [\App\Modules\Venue\Domain\Enums\VenuePermissionEnum::VIEW],
        );
        $manager = app(AccountInvitationManager::class);
        $manager->accept($invitation, $user);
        $this->assertSame('awaiting_authorization', $invitation->fresh()->progress);
        try {
            $manager->approveCompletion($invitation->fresh(), $issuer, 'Проверено основание назначения роли');
            $this->fail('A conflicting contract cannot be approved silently.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $this->assertArrayHasKey('reason', $exception->errors());
        }
        $this->assertSame('pending', $invitation->fresh()->status);
        $this->assertSame('awaiting_authorization', $invitation->fresh()->progress);
        $this->assertNull($invitation->fresh()->granted_membership_id);
        $this->assertSame(0, $invitation->events()->where('event', 'authorization_reviewed')->count());
        $this->assertSame(['view'], $membership->contract->permissions()->pluck('permission')->all());
    }

    public function test_confirmed_status_without_actual_requirements_does_not_grant_employee_role(): void
    {
        [, $venue, $invitation] = $this->invite('forced-staff@example.test', 'staff');
        $user = User::factory()->create(['status' => UserStatusEnum::UNCONFIRMED]);
        $manager = app(AccountInvitationManager::class);
        $manager->accept($invitation, $user);
        // Fixture represents an exceptional confirmation with an incomplete profile.
        $user->forceFill(['status' => UserStatusEnum::CONFIRMED])->save();
        $manager->advance($invitation->fresh(), $user);

        $this->assertSame('awaiting_account', $invitation->fresh()->progress);
        $this->assertDatabaseMissing('contract_memberships', ['scope_id' => $venue->id, 'user_id' => $user->id]);
    }

    public function test_consumed_invitation_cannot_reverify_contact(): void
    {
        [, $venue, $invitation] = $this->invite('consumed-staff@example.test', 'staff');
        $user = User::factory()->create(['status' => UserStatusEnum::UNCONFIRMED]);
        $manager = app(AccountInvitationManager::class);
        $manager->accept($invitation, $user);
        $contact = $user->identityContactsQuery()->where('value', $invitation->contact_value)->firstOrFail();
        $contact->forceFill(['verified_at' => null])->save();

        $manager->accept($invitation->fresh(), $user);

        $this->assertNull($contact->fresh()->verified_at);
        $this->assertSame(1, $invitation->events()->where('event', 'contact_verified')->count());
        $this->assertDatabaseMissing('contract_memberships', ['scope_id' => $venue->id, 'user_id' => $user->id]);
    }

    public function test_invalid_registration_returns_to_invitation_instead_of_previous_js_asset(): void
    {
        [, , $invitation, $token] = $this->invite();
        $this->get(route('account-invitations.show', $token))->assertRedirect();
        $this->withSession([
            '_previous' => ['url' => url('/assets/design-themes/court_day/example.js')],
        ])->postInvitation(route('account-invitations.register'), [
            'username' => 'invalid username',
            'password' => 'weak',
            'password_confirmation' => 'weak',
            'privacy_consent' => '1',
            'accept_invitation' => '1',
        ])->assertRedirect(route('account-invitations.continue'))
            ->assertSessionHasErrors(['username', 'password']);

        $this->assertNull($invitation->fresh()->accepted_user_id);
        $this->get(route('account-invitations.continue'))->assertOk()
            ->assertDontSee('MSKBA / ПРИГЛАШЕНИЕ')
            ->assertSee('app-invitation__title');
    }

    public function test_unchecked_acceptance_returns_to_invitation_without_referer(): void
    {
        [, , $invitation, $token] = $this->invite();
        $this->get(route('account-invitations.show', $token))->assertRedirect();
        $this->withSession([
            '_previous' => ['url' => url('/assets/design-themes/court_day/example.js')],
        ])->postInvitation(route('account-invitations.register'), [
            'username' => 'valid_invited_user',
            'password' => 'SafePass#2026',
            'password_confirmation' => 'SafePass#2026',
            'privacy_consent' => '1',
        ])->assertRedirect(route('account-invitations.continue'))
            ->assertSessionHasErrors(['accept_invitation']);

        $this->assertNull($invitation->fresh()->accepted_user_id);
    }

    public function test_invalid_existing_user_acceptance_returns_to_invitation(): void
    {
        [, , $invitation, $token] = $this->invite();
        $user = User::factory()->create(['status' => UserStatusEnum::UNCONFIRMED]);
        $this->actingAs($user)->get(route('account-invitations.show', $token));
        $this->withSession([
            '_previous' => ['url' => url('/assets/design-themes/court_day/example.js')],
        ])->postInvitation(route('account-invitations.accept'), [])
            ->assertRedirect(route('account-invitations.continue'))
            ->assertSessionHasErrors(['accept_invitation']);

        $this->assertNull($invitation->fresh()->accepted_user_id);
    }

    public function test_expired_and_revoked_links_cannot_verify_contact(): void
    {
        [$issuer, , $invitation, $token] = $this->invite();
        $user = User::factory()->create(['status' => UserStatusEnum::UNCONFIRMED]);
        $this->get(route('account-invitations.show', $token))->assertRedirect();
        $invitation->forceFill(['expires_at' => now()->subMinute()])->save();

        $this->actingAs($user)->postInvitation(route('account-invitations.accept'), [
            'accept_invitation' => '1',
        ])->assertStatus(410);
        $this->assertFalse($user->hasVerifiedPrimaryContact());

        $newUrl = app(AccountInvitationManager::class)->renew($invitation, $issuer);
        $this->get($newUrl)->assertRedirect();
        app(AccountInvitationManager::class)->revoke($invitation, $issuer);
        $this->postInvitation(route('account-invitations.accept'), [
            'accept_invitation' => '1',
        ])->assertStatus(410);
        $this->assertFalse($user->hasVerifiedPrimaryContact());
    }

}
