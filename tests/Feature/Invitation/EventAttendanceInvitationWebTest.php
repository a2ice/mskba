<?php

namespace Tests\Feature\Invitation;

use App\Modules\Event\Domain\Enums\EventStatusEnum;
use App\Modules\Event\Domain\Enums\EventTypeEnum;
use App\Modules\Event\Domain\Enums\EventVisibilityEnum;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Identity\Application\Services\CurrentActorResolver;
use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Invitation\Application\Services\EventAttendanceInvitationService;
use App\Modules\Invitation\Presentation\Http\Support\InvitationIntentSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class EventAttendanceInvitationWebTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        config()->set('features.invitations.event_attendance', true);
        $owner = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
        $recipient = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
        $actor = app(CurrentActorResolver::class)->resolve($owner, null);
        $event = Event::factory()->create([
            'organizer_actor_id' => $actor->id,
            'type' => EventTypeEnum::TRAINING,
            'visibility' => EventVisibilityEnum::PUBLIC,
            'status' => EventStatusEnum::COMPLETED,
            'starts_at' => now()->subHours(3), 'ends_at' => now()->subHour(),
        ]);
        [$record, $token] = app(EventAttendanceInvitationService::class)->issue($event, $owner);

        return [$event, $recipient, $record, $token, $owner];
    }

    public function test_guest_intent_survives_login_but_get_never_accepts(): void
    {
        [$event, $recipient, $record, $token] = $this->fixture();
        $this->get(route('attendance-invitations.show', $token))
            ->assertRedirect(route('attendance-invitations.continue'))
            ->assertHeader('Referrer-Policy', 'no-referrer');
        $this->get(route('attendance-invitations.continue'))->assertOk()
            ->assertDontSee($token);
        $key = app(InvitationIntentSession::class)->formKey($record);
        $this->post(route('attendance-invitations.begin'), ['invitation_form_key' => $key])
            ->assertRedirect(route('attendance-invitations.continue'));
        $this->assertNull($record->fresh()->accepted_user_id);
        $this->assertDatabaseMissing('event_participants', ['event_id' => $event->id, 'user_id' => $recipient->id]);

        $this->actingAs($recipient)->get(route('attendance-invitations.continue'))->assertOk();
        $this->assertNull($record->fresh()->accepted_user_id);
        $this->post(route('attendance-invitations.accept'), [
            'invitation_form_key' => $key, 'accept_invitation' => '1',
        ])->assertRedirect(route('attendance-invitations.continue'));
        $this->assertSame('completed', $record->fresh()->status);
        $this->get(route('attendance-invitations.continue'))->assertOk()->assertSee('Участие подтверждено');
    }

    public function test_old_tab_cannot_act_on_replaced_session_token_and_feature_gate_hides_routes(): void
    {
        [$event, $recipient, $record, $token, $owner] = $this->fixture();
        [$second, $token2] = app(EventAttendanceInvitationService::class)->issue($event, $owner);
        $key = app(InvitationIntentSession::class)->formKey($record);
        $this->actingAs($recipient)->get(route('attendance-invitations.show', $token));
        $this->post(route('attendance-invitations.begin'), ['invitation_form_key' => $key]);
        $this->get(route('attendance-invitations.show', $token2));
        $this->post(route('attendance-invitations.accept'), [
            'invitation_form_key' => $key, 'accept_invitation' => '1',
        ])->assertStatus(409);
        $this->assertNull($record->fresh()->accepted_user_id);
        $this->assertNull($second->fresh()->accepted_user_id);
        config()->set('features.invitations.event_attendance', false);
        $this->get(route('attendance-invitations.show', $token2))->assertNotFound();
        $this->get(route('attendance-invitations.continue'))->assertNotFound();
    }

    public function test_unconfirmed_account_is_not_accepted_and_private_title_is_hidden(): void
    {
        [$event, $recipient, $record, $token] = $this->fixture();
        $event->update(['visibility' => EventVisibilityEnum::PRIVATE, 'title' => 'Private historical training title']);
        $recipient->update(['status' => UserStatusEnum::UNCONFIRMED]);
        $this->get(route('attendance-invitations.show', $token));
        $this->get(route('attendance-invitations.continue'))->assertOk()->assertDontSee($event->title);
        $key = app(InvitationIntentSession::class)->formKey($record);
        $this->actingAs($recipient)->post(route('attendance-invitations.begin'), ['invitation_form_key' => $key])
            ->assertRedirect(route('attendance-invitations.continue'));
        $this->post(route('attendance-invitations.confirmation'), ['invitation_form_key' => $key])
            ->assertRedirect(route('account.confirmation'));
        $this->post(route('attendance-invitations.accept'), [
            'invitation_form_key' => $key, 'accept_invitation' => '1',
        ])->assertForbidden();
        $this->assertNull($record->fresh()->accepted_user_id);
        $this->assertDatabaseMissing('event_participants', ['event_id' => $event->id, 'user_id' => $recipient->id]);
    }
}
