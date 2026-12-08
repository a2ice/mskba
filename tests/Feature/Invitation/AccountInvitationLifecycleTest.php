<?php

namespace Tests\Feature\Invitation;

use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Enums\UserSystemRoleEnum;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Invitation\Application\Services\AccountInvitationManager;
use App\Modules\Invitation\Domain\Enums\InvitationDecisionStatusEnum;
use App\Modules\Invitation\Domain\Enums\InvitationInteractionStatusEnum;
use App\Modules\Venue\Domain\Models\Venue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class AccountInvitationLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private function invitation(): array
    {
        config()->set('mail.default', 'smtp');
        config()->set('features.venue_rental.rental_flow', true);
        Mail::fake();

        $issuer = User::factory()->create([
            'system_role' => UserSystemRoleEnum::SUPERADMIN,
            'status' => UserStatusEnum::CONFIRMED,
        ]);
        $venue = Venue::factory()->create();
        [$invitation] = app(AccountInvitationManager::class)->create(
            $issuer, 'lifecycle@example.test', 'venue', $venue->id,
            'owner', 'Lifecycle test', null, 7,
        );

        return [$issuer, $invitation];
    }

    public function test_legacy_venue_invitation_has_shared_restricted_context_and_preserves_fields(): void
    {
        [, $invitation] = $this->invitation();
        $descriptor = $invitation->descriptor();

        $this->assertSame('administrative', $descriptor->context->category->value);
        $this->assertSame('venue', $descriptor->context->kind->value);
        $this->assertSame((int) $invitation->scope_id, $descriptor->context->entityId);
        $this->assertSame('venue_representation', $descriptor->context->purpose->value);
        $this->assertSame('fixed_contact', $descriptor->recipient->mode->value);
        $this->assertSame($invitation->contact_value, $descriptor->recipient->contactValue);
        $this->assertNull($descriptor->recipient->userId);
        $this->assertNull($invitation->accepted_user_id);
        $this->assertNull($invitation->contact_verified_at);
    }

    public function test_persisted_user_recipient_is_not_an_administrative_grant(): void
    {
        [$issuer] = $this->invitation();
        $recipient = User::factory()->create();
        $other = User::factory()->create();
        $token = bin2hex(random_bytes(32));
        $record = \App\Modules\Invitation\Domain\Models\AccountInvitation::query()->create([
            'public_id' => (string) \Illuminate\Support\Str::uuid(),
            'token_hash' => hash('sha256', $token),
            'created_by_user_id' => $issuer->id,
            'category' => 'user',
            'purpose' => 'event_participation',
            'scope_type' => 'event',
            'scope_id' => 42,
            'recipient_mode' => 'canonical_user',
            'recipient_user_id' => $recipient->id,
            'contact_type' => null,
            'contact_value' => null,
            'role' => null,
            'title' => 'Event invitation',
            'status' => 'pending',
            'progress' => 'created',
            'expires_at' => now()->addDays(7),
        ]);
        $descriptor = $record->fresh()->descriptor();
        $access = app(\App\Modules\Invitation\Application\Services\InvitationRecipientAccess::class);
        $this->assertSame('canonical_user', $descriptor->recipient->mode->value);
        $this->assertTrue($access->matchesVerifiedIdentity($descriptor->recipient, $recipient));
        $this->assertFalse($access->matchesVerifiedIdentity($descriptor->recipient, $other));
        $this->assertFalse($record->isVenueAdministration());
        $this->get(route('account-invitations.show', $token))->assertNotFound();
        $this->assertNull($record->fresh()->accepted_user_id);
        $this->assertDatabaseMissing('contract_memberships', ['user_id' => $recipient->id]);
    }

    public function test_nonvenue_record_cannot_use_legacy_administrative_token_or_acceptance(): void
    {
        [$issuer, $invitation] = $this->invitation();
        $manager = app(AccountInvitationManager::class);
        $token = basename(parse_url($manager->renew($invitation, $issuer, 7), PHP_URL_PATH));
        $invitation->refresh()->forceFill(['scope_type' => 'event'])->save();

        $this->get(route('account-invitations.show', $token))->assertNotFound();
        $user = User::factory()->create();
        try {
            $manager->accept($invitation, $user);
            $this->fail('A different context must not enter venue acceptance.');
        } catch (HttpException $exception) {
            $this->assertSame(410, $exception->getStatusCode());
        }

        $this->assertNull($invitation->fresh()->accepted_user_id);
        $this->assertNull($invitation->fresh()->contact_verified_at);
        $this->assertDatabaseMissing('contract_memberships', ['user_id' => $user->id]);
    }

    public function test_interaction_does_not_change_recipient_decision_or_complete_invitation(): void
    {
        [, $invitation] = $this->invitation();
        $manager = app(AccountInvitationManager::class);
        $this->assertSame(InvitationDecisionStatusEnum::PENDING, $invitation->decisionStatus());
        $this->assertSame(InvitationInteractionStatusEnum::SENT, $invitation->interactionStatus());

        $manager->seen($invitation);
        $invitation->refresh();
        $this->assertSame(InvitationInteractionStatusEnum::VIEWED, $invitation->interactionStatus());
        $this->assertTrue($manager->markInterested($invitation));
        $invitation->refresh();
        $this->assertSame(InvitationInteractionStatusEnum::INTERESTED, $invitation->interactionStatus());
        $this->assertSame(InvitationDecisionStatusEnum::PENDING, $invitation->decisionStatus());
        $this->assertNull($invitation->accepted_user_id);
        $this->assertNull($invitation->contact_verified_at);
        $this->assertNull($invitation->completed_at);

        $manager->accept($invitation, User::factory()->create());
        $this->travel(8)->days();
        $invitation->refresh();
        $this->assertSame(InvitationDecisionStatusEnum::ACCEPTED, $invitation->decisionStatus());
        $this->assertSame(InvitationInteractionStatusEnum::INTERESTED, $invitation->interactionStatus());
        $this->assertSame('pending', $invitation->effectiveStatus());
        $this->assertSame('awaiting_ownership', $invitation->progress);
        $this->assertSame('awaiting_ownership', $invitation->outcome()->value);
        $this->assertNull($invitation->completed_at);
    }

    public function test_revocation_and_expiry_are_distinct_from_interaction(): void
    {
        [$issuer, $invitation] = $this->invitation();
        $manager = app(AccountInvitationManager::class);
        $manager->seen($invitation);
        $this->travel(8)->days();
        $invitation->refresh();
        $this->assertSame(InvitationDecisionStatusEnum::EXPIRED, $invitation->decisionStatus());
        $this->assertSame(InvitationInteractionStatusEnum::VIEWED, $invitation->interactionStatus());

        $manager->revoke($invitation, $issuer);
        $invitation->refresh();
        $this->assertSame(InvitationDecisionStatusEnum::REVOKED, $invitation->decisionStatus());
        $this->assertSame(InvitationInteractionStatusEnum::VIEWED, $invitation->interactionStatus());
        $this->assertNull($invitation->accepted_user_id);
    }

    private function verifiedRecipient(string $email): User
    {
        $user = User::factory()->create(['status' => UserStatusEnum::UNCONFIRMED]);
        $contact = app(\App\Modules\Contact\Application\UseCases\CreateContactForUserHandler::class)->handle(
            $user, new \App\Modules\Contact\Application\DTO\CreateContactDTO(
                \App\Modules\Contact\Domain\Enums\ContactTypeEnum::EMAIL, $email,
            ),
        );
        $contact->forceFill(['verified_at' => now()])->save();

        return $user;
    }

    public function test_verified_recipient_can_decline_and_undo_without_grant_or_contact_claim(): void
    {
        [$issuer, $invitation] = $this->invitation();
        $manager = app(AccountInvitationManager::class);
        $user = $this->verifiedRecipient($invitation->contact_value);
        $record = $manager->respondDecline($invitation, $user);
        $this->assertSame(InvitationDecisionStatusEnum::DECLINED, $record->decisionStatus());
        $this->assertSame('declined', $record->effectiveStatus());
        $this->assertFalse($record->canManageLink());
        $this->assertTrue($record->canRevokeLink());
        $manager->respondDecline($record, $user);
        $this->assertSame(1, $record->events()->where('event', 'declined')->count());
        $this->assertNull($record->accepted_user_id);
        $this->assertNull($record->contact_verified_at);
        $this->assertNull($record->granted_membership_id);

        $record = $manager->respondDecline($record, $user, true);
        $this->assertSame(InvitationDecisionStatusEnum::PENDING, $record->decisionStatus());
        $manager->respondDecline($record, $user, true);
        $this->assertSame(1, $record->events()->where('event', 'decline_undone')->count());
        $this->assertDatabaseCount('contacts', 1);
        $this->assertDatabaseMissing('contract_memberships', ['scope_id' => $record->scope_id, 'user_id' => $user->id]);

        $record = $manager->respondDecline($record, $user);
        $manager->revoke($record, $issuer);
        try {
            $manager->respondDecline($record, $user, true);
            $this->fail('A revoked decline cannot be undone.');
        } catch (HttpException $exception) {
            $this->assertSame(410, $exception->getStatusCode());
        }
    }

    public function test_decline_rejects_unverified_wrong_identity_and_stale_revision(): void
    {
        [$issuer, $invitation] = $this->invitation();
        $manager = app(AccountInvitationManager::class);
        $wrong = User::factory()->create();
        try {
            $manager->respondDecline($invitation, $wrong);
            $this->fail('Possession of the link alone is not identity proof for decline.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        $this->assertSame(InvitationDecisionStatusEnum::PENDING, $invitation->fresh()->decisionStatus());
        $recipient = $this->verifiedRecipient($invitation->contact_value);
        $stale = clone $invitation;
        $manager->renew($invitation, $issuer, 14);
        try {
            $manager->respondDecline($stale, $recipient);
            $this->fail('Stale token revision must not mutate the current invitation.');
        } catch (HttpException $exception) {
            $this->assertSame(410, $exception->getStatusCode());
        }
        $this->assertSame(0, $invitation->events()->where('event', 'declined')->count());
    }

    public function test_decline_undo_rejects_expiry_and_duplicate_replacement(): void
    {
        [$issuer, $invitation] = $this->invitation();
        $manager = app(AccountInvitationManager::class);
        $user = $this->verifiedRecipient($invitation->contact_value);
        $record = $manager->respondDecline($invitation, $user);
        $manager->create($issuer, $record->contact_value, 'venue', $record->scope_id,
            'owner', 'Replacement', null, 7);
        try {
            $manager->respondDecline($record, $user, true);
            $this->fail('Undo must not create a duplicate pending invitation.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('email', $exception->errors());
        }
        $this->travel(8)->days();
        try {
            $manager->respondDecline($record, $user, true);
            $this->fail('Expired refusal cannot be undone.');
        } catch (HttpException $exception) {
            $this->assertSame(410, $exception->getStatusCode());
        }
        $this->assertSame(InvitationDecisionStatusEnum::DECLINED, $record->fresh()->decisionStatus());
    }

    public function test_accepted_invitation_is_not_manageable_while_ownership_is_pending(): void
    {
        [$issuer, $invitation] = $this->invitation();
        $user = User::factory()->create();
        $manager = app(AccountInvitationManager::class);
        $manager->accept($invitation, $user);
        $invitation->refresh();

        $this->assertSame('pending', $invitation->status);
        $this->assertSame('Принято', $invitation->invitationStatusLabel());
        $this->assertFalse($invitation->canManageLink());

        try {
            $manager->renew($invitation, $issuer, 14);
            $this->fail('Accepted invitation must not be renewed.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('days', $exception->errors());
        }

        try {
            $manager->revoke($invitation, $issuer);
            $this->fail('Accepted invitation must not be revoked.');
        } catch (HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }

        $invitation->refresh();
        $this->assertSame('pending', $invitation->status);
        $this->assertSame($user->id, $invitation->accepted_user_id);
        $this->assertNull($invitation->revoked_at);
    }

    public function test_accepted_invitation_prevents_duplicate_after_link_expiry(): void
    {
        [$issuer, $invitation] = $this->invitation();
        $manager = app(AccountInvitationManager::class);
        $manager->accept($invitation, User::factory()->create());
        $this->travel(8)->days();
        $invitation->refresh();

        $this->assertTrue($invitation->isExpired());
        $this->assertSame('pending', $invitation->effectiveStatus());
        $this->assertFalse($invitation->canManageLink());

        try {
            $manager->create(
                $issuer, $invitation->contact_value, 'venue', $invitation->scope_id,
                'owner', 'Duplicate', null, 7,
            );
            $this->fail('An accepted pending invitation must prevent duplicates after link expiry.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('email', $exception->errors());
        }

        $this->assertSame(1, $invitation->newQuery()
            ->where('contact_value', $invitation->contact_value)
            ->where('scope_id', $invitation->scope_id)->count());
    }

    public function test_renewal_records_actor_and_both_expiration_dates(): void
    {
        [$issuer, $invitation] = $this->invitation();
        $oldExpiry = $invitation->expires_at->toIso8601String();

        app(AccountInvitationManager::class)->renew($invitation, $issuer, 14);
        $invitation->refresh();

        $event = $invitation->events()->where('event', 'link_renewed')->firstOrFail();
        $this->assertSame($issuer->id, $event->details['issuer_id']);
        $this->assertSame($oldExpiry, $event->details['previous_expires_at']);
        $this->assertSame($invitation->expires_at->toIso8601String(), $event->details['expires_at']);
        $this->assertTrue($invitation->canManageLink());
    }

    public function test_restore_rotates_link_preserves_history_and_rejects_stale_acceptance(): void
    {
        [$issuer, $invitation] = $this->invitation();
        $manager = app(AccountInvitationManager::class);
        $stale = clone $invitation;
        $previousHash = $invitation->token_hash;
        $previousExpiry = $invitation->expires_at->toIso8601String();
        $manager->revoke($invitation, $issuer);
        $invitation->refresh();
        $this->assertTrue($invitation->canRestoreLink());
        $this->assertSame('Аннулировано', $invitation->systemStatusLabel());
        $previousRevocation = $invitation->revoked_at->toIso8601String();

        $url = $manager->restore($invitation, $issuer, 14, 'Получатель снова готов подключиться');
        $invitation->refresh();

        $this->assertSame('pending', $invitation->status);
        $this->assertSame('Восстановлено', $invitation->systemStatusLabel());
        $this->assertFalse($invitation->canRestoreLink());
        $this->assertNull($invitation->revoked_at);
        $this->assertNotSame($previousHash, $invitation->token_hash);
        $this->assertNull($invitation->accepted_user_id);
        $token = basename(parse_url($url, PHP_URL_PATH));
        $this->assertSame($invitation->id, $manager->findByToken($token)->id);
        $event = $invitation->events()->where('event', 'restored')->firstOrFail();
        $this->assertSame($issuer->id, $event->details['issuer_id']);
        $this->assertSame('Получатель снова готов подключиться', $event->details['reason']);
        $this->assertSame($previousRevocation, $event->details['previous_revoked_at']);
        $this->assertSame($previousExpiry, $event->details['previous_expires_at']);
        $this->assertSame($invitation->expires_at->toIso8601String(), $event->details['expires_at']);
        $this->assertTrue($invitation->events()->where('event', 'revoked')->exists());

        $manager->seen($stale);
        $this->assertSame(0, $invitation->fresh()->views_count);
        try {
            $manager->accept($stale, User::factory()->create());
            $this->fail('A stale token revision must not be accepted after restoration.');
        } catch (HttpException $exception) {
            $this->assertSame(410, $exception->getStatusCode());
        }
        $this->assertNull($invitation->fresh()->accepted_user_id);
    }

    public function test_restore_rejects_duplicate_live_invitation(): void
    {
        [$issuer, $invitation] = $this->invitation();
        $manager = app(AccountInvitationManager::class);
        $manager->revoke($invitation, $issuer);
        $manager->create($issuer, $invitation->contact_value, 'venue', $invitation->scope_id,
            'owner', 'New invitation', null, 7);

        try {
            $manager->restore($invitation, $issuer, 7, 'Повторное подключение');
            $this->fail('Restoration must not create a duplicate active invitation.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('email', $exception->errors());
        }
        $this->assertSame('revoked', $invitation->fresh()->status);
        $this->assertFalse($invitation->events()->where('event', 'restored')->exists());
    }

    public function test_renewal_rejects_duplicate_after_expiry(): void
    {
        [$issuer, $invitation] = $this->invitation();
        $manager = app(AccountInvitationManager::class);
        $this->travel(8)->days();
        $manager->create($issuer, $invitation->contact_value, 'venue', $invitation->scope_id,
            'owner', 'Replacement invitation', null, 7);

        try {
            $manager->renew($invitation, $issuer, 7);
            $this->fail('Renewing an expired link must not create a duplicate active invitation.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('email', $exception->errors());
        }
        $this->assertTrue($invitation->fresh()->isExpired());
    }
}
