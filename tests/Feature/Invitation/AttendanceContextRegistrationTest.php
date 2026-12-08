<?php

namespace Tests\Feature\Invitation;

use App\Modules\Event\Domain\Enums\EventStatusEnum;
use App\Modules\Event\Domain\Enums\EventTypeEnum;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Identity\Application\Services\CurrentActorResolver;
use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Identity\Domain\Models\UserConsent;
use App\Modules\Invitation\Application\Services\EventAttendanceInvitationService;
use App\Modules\Invitation\Presentation\Http\Support\InvitationIntentSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class AttendanceContextRegistrationTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(bool $addressed = false): array
    {
        config()->set('features.invitations.event_attendance', true);
        config()->set('features.invitations.event_trust_recording', false);
        $owner = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
        $actor = app(CurrentActorResolver::class)->resolve($owner, null);
        $event = Event::factory()->create([
            'organizer_actor_id' => $actor->id, 'type' => EventTypeEnum::TRAINING,
            'status' => EventStatusEnum::COMPLETED,
            'starts_at' => now()->subHours(3), 'ends_at' => now()->subHour(),
        ]);
        $recipient = $addressed ? User::factory()->create(['status' => UserStatusEnum::CONFIRMED]) : null;
        [$record, $token] = app(EventAttendanceInvitationService::class)->issue($event, $owner, $recipient);
        $key = app(InvitationIntentSession::class)->formKey($record);
        $this->get(route('attendance-invitations.show', $token));
        $this->post(route('attendance-invitations.begin'), ['invitation_form_key' => $key])
            ->assertRedirect(route('attendance-invitations.continue'));

        return [$event, $record, $key];
    }

    private function payload(string $key): array
    {
        return [
            'invitation_form_key' => $key, 'username' => 'attendance_test_player',
            'password' => 'Secure1!', 'password_confirmation' => 'Secure1!',
            'first_name' => 'Иван', 'privacy_consent' => '1', 'accept_invitation' => '1',
            'role' => 'coach', 'system_role' => 'superadmin',
        ];
    }

    public function test_context_registration_preserves_consent_and_does_not_consume_link_until_ready(): void
    {
        [$event, $record, $key] = $this->fixture();
        $this->get(route('attendance-invitations.continue'))->assertOk()->assertSee('Давайте познакомимся');
        $this->post(route('attendance-invitations.register'), $this->payload($key))->assertRedirect();
        $user = User::query()->where('username', 'attendance_test_player')->sole();
        $this->assertAuthenticatedAs($user);
        $this->assertSame('Иван', $user->profile->first_name);
        $this->assertSame(UserStatusEnum::UNCONFIRMED, $user->status);
        $this->assertSame('user', $user->system_role->value);
        $this->assertTrue($user->hasActiveRole('player'));
        $this->assertFalse($user->hasActiveRole('coach'));
        $this->assertTrue($user->consents()->where('type', UserConsent::TYPE_PERSONAL_DATA_PROCESSING)->exists());
        $this->assertNull($record->fresh()->accepted_user_id);
        $this->assertDatabaseMissing('event_participants', ['event_id' => $event->id, 'user_id' => $user->id]);

        // Simulate the completion of the independent existing verification
        // handlers; this test exercises the invitation continuation boundary.
        $user->forceFill(['status' => UserStatusEnum::CONFIRMED,
            'personal_data_distribution_setup_completed_at' => now()])->save();
        $this->actingAs($user->fresh())->get(route('attendance-invitations.continue'))
            ->assertOk()->assertSee('data-attendance-auto-resume', false);
        $this->assertNull($record->fresh()->accepted_user_id);
        $this->post(route('attendance-invitations.accept'), [
            'invitation_form_key' => $key, 'automatic' => '1', 'accept_invitation' => '1',
        ])->assertRedirect(route('attendance-invitations.continue'));
        $this->assertSame('completed', $record->fresh()->status);
    }

    public function test_missing_consent_cannot_register_and_addressed_link_cannot_create_account(): void
    {
        [, $record, $key] = $this->fixture();
        $this->post(route('attendance-invitations.register'), array_replace($this->payload($key), ['privacy_consent' => '0']))
            ->assertSessionHasErrors('privacy_consent');
        $this->assertDatabaseMissing('users', ['username' => 'attendance_test_player']);
        $this->assertNull($record->fresh()->accepted_user_id);
        [, $target, $targetKey] = $this->fixture(true);
        $this->post(route('attendance-invitations.register'), $this->payload($targetKey))->assertStatus(409);
        $this->assertNull($target->fresh()->accepted_user_id);
    }

    public function test_guest_intent_does_not_authorize_automatic_acceptance_for_unrelated_account(): void
    {
        [, $record, $key] = $this->fixture();
        $user = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
        $this->actingAs($user)->post(route('attendance-invitations.accept'), [
            'invitation_form_key' => $key, 'automatic' => '1', 'accept_invitation' => '1',
        ])->assertForbidden();
        $this->assertNull($record->fresh()->accepted_user_id);
    }
}
