<?php

namespace Tests\Feature\Invitation;

use App\Modules\Event\Domain\Enums\EventStatusEnum;
use App\Modules\Event\Domain\Enums\EventTypeEnum;
use App\Modules\Event\Domain\Enums\EventVisibilityEnum;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Identity\Application\Services\CurrentActorResolver;
use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Invitation\Application\Services\EventParticipationInvitationService;
use App\Modules\Invitation\Presentation\Http\Support\InvitationIntentSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class ParticipationContextRegistrationTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(bool $paid = false, ?User $recipient = null): array
    {
        config()->set('features.invitations.event_participation', true);
        config()->set('features.invitations.event_trust_recording', false);
        $owner = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
        $actor = app(CurrentActorResolver::class)->resolve($owner, null);
        $event = Event::factory()->create([
            'organizer_actor_id' => $actor->id, 'type' => EventTypeEnum::TRAINING,
            'status' => EventStatusEnum::PUBLISHED, 'visibility' => EventVisibilityEnum::PRIVATE,
            'title' => 'Private training invitation', 'description' => 'Bring indoor shoes',
            'starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addHours(2),
            'is_paid' => $paid, 'participant_cost_minor' => $paid ? 130000 : 0,
        ]);
        $service = app(EventParticipationInvitationService::class);
        [$record, $token] = $service->issue($event, $owner, $recipient);

        return [$event, $owner, $record, $token, app(InvitationIntentSession::class)->formKey($record)];
    }

    private function begin(string $token, string $key, string $decision = 'accept'): void
    {
        $this->get(route('event-invitations.show', $token))->assertRedirect(route('event-invitations.continue'))
            ->assertHeader('Referrer-Policy', 'no-referrer');
        $this->post(route('event-invitations.begin'), ['invitation_form_key' => $key, 'decision' => $decision])
            ->assertRedirect(route('event-invitations.continue'));
    }

    public function test_external_undated_draft_preview_and_paid_reconfirmation(): void
    {
        [$event, $owner, $record, $token, $key] = $this->fixture(true);
        $venue = $event->venue;
        $event->forceFill(['status' => EventStatusEnum::DRAFT, 'draft_first' => true,
            'booking_deferred' => true, 'starts_at' => null, 'ends_at' => null, 'venue_id' => null,
            'venue_court_id' => null, 'proposed_time_options' => []])->save();
        $service = app(EventParticipationInvitationService::class);
        [$record, $token] = $service->issue($event, $owner, null, 7);
        $key = app(InvitationIntentSession::class)->formKey($record);
        $this->assertTrue($record->expires_at->isFuture());
        $this->begin($token, $key);
        $this->get(route('event-invitations.continue'))->assertOk()->assertSee($event->title)
            ->assertSee('Дата уточняется')->assertSee('Место уточняется')->assertSee('1 300,00');
        $player = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
        $this->actingAs($player)->post(route('event-invitations.respond'), [
            'invitation_form_key' => $key, 'confirm_decision' => '1', 'cost_acknowledged' => '1',
            'cost_terms_version' => $service->participationTerms($event->fresh())['version'],
        ])->assertRedirect(route('account.invitations.show', $record->public_id));
        $this->assertSame('completed', $record->fresh()->status);
        $this->assertDatabaseCount('event_participation_invoices', 0);
        $event->refresh();
        // Same scheduling version used by the actual publication handler.
        $event->forceFill(['status' => EventStatusEnum::PUBLISHED, 'venue_id' => $venue->id,
            'starts_at' => now()->addDays(3), 'ends_at' => now()->addDays(3)->addHours(2),
            'participant_cost_minor' => 150000, 'participation_confirmation_version' => $event->participation_confirmation_version + 1])->save();
        $newVersion = $event->participation_confirmation_version;
        $terms = $service->participationTerms($event);
        $this->get(route('account.invitations.show', $record->public_id))->assertOk()->assertSee('1 500,00');
        $this->post(route('account.invitations.respond', $record->public_id), ['decision' => 'reconfirm',
            'confirmation_version' => $newVersion])->assertSessionHasErrors('cost_terms_version');
        $this->post(route('account.invitations.respond', $record->public_id), ['decision' => 'reconfirm',
            'confirmation_version' => $newVersion, 'cost_acknowledged' => '1', 'cost_terms_version' => $terms['version']])->assertRedirect();
        $this->assertDatabaseHas('event_participants', ['event_id' => $event->id, 'user_id' => $player->id,
            'status' => 'confirmed', 'confirmation_version' => $newVersion]);
        $this->assertSame(150000, $record->events()->where('event', 'participation_reconfirmed')->sole()->details['participation_terms']['amount_minor']);
        $event->increment('participation_confirmation_version');
        $this->post(route('account.invitations.respond', $record->public_id), ['decision' => 'decline_reconfirmation',
            'confirmation_version' => $event->participation_confirmation_version])->assertRedirect();
        $this->assertDatabaseHas('event_participants', ['event_id' => $event->id, 'user_id' => $player->id, 'status' => 'left']);
        $this->assertSame('completed', $record->fresh()->status);
        $this->assertDatabaseCount('event_participation_invoices', 0);
    }

    public function test_private_paid_link_preview_registration_and_single_identity_claim(): void
    {
        [$event, $owner, $record, $token, $key] = $this->fixture(true);
        $this->begin($token, $key);
        $this->get(route('event-invitations.continue'))->assertOk()
            ->assertSee($event->title)->assertSee($event->description)->assertSee($event->venue->name)
            ->assertSee('1 300,00')->assertDontSee($token);
        $this->assertNull($record->fresh()->recipient_user_id);
        $this->post(route('event-invitations.register'), [
            'invitation_form_key' => $key, 'username' => 'external_player',
            'first_name' => 'Ivan', 'password' => 'Secure1!', 'password_confirmation' => 'Secure1!',
            'privacy_consent' => '1', 'system_role' => 'superadmin',
        ])->assertRedirect();
        $user = User::query()->where('username', 'external_player')->sole();
        $this->assertAuthenticatedAs($user);
        $this->assertSame(UserStatusEnum::UNCONFIRMED, $user->status);
        $this->assertSame('user', $user->system_role->value);
        $this->assertNull($record->fresh()->recipient_user_id);
        $this->assertDatabaseMissing('event_participants', ['event_id' => $event->id, 'user_id' => $user->id]);
        $user->forceFill(['status' => UserStatusEnum::CONFIRMED,
            'personal_data_distribution_setup_completed_at' => now()])->save();
        $this->actingAs($user->fresh())->get(route('event-invitations.continue'))->assertOk()->assertSee('cost_terms_version');
        $service = app(EventParticipationInvitationService::class);
        $terms = $service->participationTerms($event->fresh());
        $event->update(['participant_cost_minor' => 150000]);
        $this->post(route('event-invitations.respond'), ['invitation_form_key' => $key, 'confirm_decision' => '1',
            'cost_acknowledged' => '1', 'cost_terms_version' => $terms['version']])
            ->assertSessionHasErrors('cost_terms_version');
        $this->assertNull($record->fresh()->recipient_user_id);
        $this->post(route('event-invitations.respond'), ['invitation_form_key' => $key, 'confirm_decision' => '1',
            'cost_acknowledged' => '1', 'cost_terms_version' => $service->participationTerms($event->fresh())['version']])
            ->assertRedirect(route('account.invitations.show', $record->public_id));
        $this->assertSame('completed', $record->fresh()->status);
        $this->assertSame($user->id, $record->fresh()->recipient_user_id);
        $this->assertDatabaseHas('event_participants', ['event_id' => $event->id, 'user_id' => $user->id, 'status' => 'confirmed']);
        $outsider = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
        $this->actingAs($outsider)->get(route('event-invitations.show', $token))->assertRedirect(route('event-invitations.continue'));
        $this->get(route('event-invitations.continue'))->assertOk()->assertDontSee($event->title);
        $this->post(route('event-invitations.begin'), ['invitation_form_key' => $key, 'decision' => 'accept'])->assertStatus(410);
        $this->assertDatabaseMissing('event_participants', ['event_id' => $event->id, 'user_id' => $outsider->id]);
    }

    public function test_addressed_private_link_has_guest_preview_but_cannot_be_claimed_by_other_account(): void
    {
        $recipient = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
        [$event, , $record, $token, $key] = $this->fixture(false, $recipient);
        $this->begin($token, $key);
        $this->get(route('event-invitations.continue'))->assertOk()->assertSee($event->title)->assertDontSee('external_player');
        $this->post(route('event-invitations.register'), ['invitation_form_key' => $key])->assertStatus(409);
        $outsider = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
        $this->actingAs($outsider)->post(route('event-invitations.respond'), [
            'invitation_form_key' => $key, 'confirm_decision' => '1',
        ])->assertForbidden();
        $this->assertNull($record->fresh()->accepted_user_id);
    }

    public function test_interest_binds_single_use_link_without_joining_and_can_be_accepted_later(): void
    {
        [$event, , $record, $token, $key] = $this->fixture();
        $this->begin($token, $key, 'interested');
        $user = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
        $this->actingAs($user)->post(route('event-invitations.respond'), [
            'invitation_form_key' => $key, 'confirm_decision' => '1',
        ])->assertRedirect(route('account.invitations.show', $record->public_id));
        $this->assertSame($user->id, $record->fresh()->recipient_user_id);
        $this->assertNotNull($record->fresh()->interested_at);
        $this->assertDatabaseMissing('event_participants', ['event_id' => $event->id, 'user_id' => $user->id]);
        $this->post(route('account.invitations.respond', $record->public_id), ['decision' => 'accept'])->assertRedirect();
        $this->assertSame('completed', $record->fresh()->status);
    }
}
