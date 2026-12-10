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
use App\Modules\Invitation\Application\Services\EventParticipationInvitationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class UserInvitationWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        config()->set('features.invitations.event_participation', true);
        config()->set('features.invitations.event_attendance', true);
        config()->set('features.invitations.event_trust_recording', false);
        $owner = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
        $recipient = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
        $actor = app(CurrentActorResolver::class)->resolve($owner, null);
        $event = Event::factory()->create([
            'organizer_actor_id' => $actor->id, 'type' => EventTypeEnum::TRAINING,
            'status' => EventStatusEnum::PUBLISHED, 'visibility' => EventVisibilityEnum::PUBLIC,
            'starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addHours(2),
            'title' => 'Future invitation training', 'max_participants' => 10,
            'is_paid' => false, 'participant_cost_minor' => 0,
        ]);
        [$record, $token] = app(EventParticipationInvitationService::class)->issue($event, $owner, $recipient);

        return [$event, $owner, $recipient, $record, $token];
    }

    public function test_incoming_and_outgoing_scope_and_authenticated_response(): void
    {
        [$event, $owner, $recipient, $record, $token] = $this->fixture();
        $detail = route('account.invitations.show', $record->public_id);
        $response = route('account.invitations.respond', $record->public_id);
        $this->get(route('event-invitations.show', $token))->assertRedirect(route('event-invitations.continue'))
            ->assertHeader('Referrer-Policy', 'no-referrer');
        $this->actingAs($owner)->get(route('account.invitations', ['direction' => 'outgoing']))
            ->assertOk()->assertSee($detail)->assertSee('Получатель')->assertSee($recipient->nickname ?: $recipient->username)->assertDontSee($token);
        $this->get(route('account.invitations'))->assertOk()->assertDontSee($detail);
        $this->post($response, ['decision' => 'accept'])->assertForbidden();
        $outsider = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
        $this->actingAs($outsider)->get($detail)->assertNotFound();
        $this->post($response, ['decision' => 'accept'])->assertNotFound();
        $this->get(route('account.invitations'))->assertOk()->assertDontSee($detail);

        $this->actingAs($recipient)->get(route('account.invitations'))->assertOk()->assertSee($detail)->assertSee('Отправитель')->assertSee($owner->nickname ?: $owner->username);
        $this->get($detail)->assertOk()->assertSee('Отправитель')->assertDontSee($token);
        $this->assertNull($record->fresh()->accepted_user_id);
        $this->post($response, ['decision' => 'revoke'])->assertForbidden();
        $this->post($response, ['decision' => 'interested'])->assertRedirect($detail);
        $this->assertNull($record->fresh()->accepted_user_id);
        $this->post($response, ['decision' => 'accept'])->assertRedirect($detail);
        $this->assertSame('completed', $record->fresh()->status);
        $this->get(route('account.invitations', ['status' => 'pending']))->assertOk()->assertDontSee($detail);
        $this->get(route('account.invitations', ['status' => 'accepted']))->assertOk()->assertSee($detail);
    }

    public function test_invitation_peer_avatar_is_independent_of_closed_profile(): void
    {
        [, $owner, $recipient, $record] = $this->fixture();
        $recipient->forceFill(['personal_data_distribution_required_at' => null, 'username' => 'invitation_avatar_peer'])->save();
        $profile = $recipient->createProfile(['first_name' => 'Private', 'last_name' => 'Name']);
        $profile->media()->create(['collection' => 'avatar', 'disk' => 'public', 'path' => 'avatars/invitation-peer.webp', 'is_featured' => true]);
        foreach (['profile' => 'nobody', 'discoverability' => 'everyone', 'avatar' => 'everyone'] as $type => $visibility) {
            $recipient->privacySettings()->updateOrCreate(['type' => $type], ['visibility' => $visibility]);
        }
        $presentation = app(\App\Modules\Invitation\Application\Services\InvitationPeerPresentation::class);
        $data = $presentation->describe($record, $owner, false);
        $this->assertSame('/storage/avatars/invitation-peer.webp', $data['avatar_url']);
        $this->assertNull($data['url']);
        $this->assertSame($recipient->nickname ?: $recipient->username, $data['name']);

        // The existing invitation grants its own context, not search access.
        $recipient->privacySettings()->where('type', 'discoverability')->update(['visibility' => 'nobody']);
        $hiddenFromSearch = $presentation->describe($record, $owner, false);
        $this->assertSame('/storage/avatars/invitation-peer.webp', $hiddenFromSearch['avatar_url']);
        $this->assertNull($hiddenFromSearch['url']);
        $this->assertSame('Пользователь недоступен', $hiddenFromSearch['name']);

        $recipient->privacySettings()->where('type', 'avatar')->update(['visibility' => 'nobody']);
        $this->assertNull($presentation->describe($record, $owner, false)['avatar_url']);
    }

    public function test_unassigned_attendance_only_appears_for_issuer_or_accepted_recipient(): void
    {
        [$event, $owner, $recipient] = $this->fixture();
        $historical = Event::factory()->create([
            'organizer_actor_id' => $event->organizer_actor_id, 'type' => EventTypeEnum::TRAINING,
            'status' => EventStatusEnum::COMPLETED, 'visibility' => EventVisibilityEnum::PRIVATE,
            'starts_at' => now()->subHours(3), 'ends_at' => now()->subHour(),
            'title' => 'Private historical title',
        ]);
        $service = app(EventAttendanceInvitationService::class);
        [$record, $token] = $service->issue($historical, $owner);
        $detail = route('account.invitations.show', $record->public_id);
        $this->actingAs($recipient)->get($detail)->assertNotFound();
        $this->get(route('account.invitations'))->assertOk()->assertDontSee($detail);
        $service->accept($record, $recipient);
        $this->get(route('account.invitations'))->assertOk()->assertSee($detail);
        $this->get($detail)->assertOk()->assertSee('Фактическое участие подтверждено.')
            ->assertDontSee($historical->title)->assertDontSee($token);
        config()->set('features.invitations.event_participation', false);
        config()->set('features.invitations.event_attendance', false);
        $this->get(route('account.invitations'))->assertNotFound();
    }
}
