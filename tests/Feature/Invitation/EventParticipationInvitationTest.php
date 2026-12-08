<?php

namespace Tests\Feature\Invitation;

use App\Modules\Event\Application\UseCases\JoinEventHandler;
use App\Modules\Event\Domain\Enums\EventStatusEnum;
use App\Modules\Event\Domain\Enums\EventTypeEnum;
use App\Modules\Event\Domain\Enums\EventVisibilityEnum;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Identity\Application\Services\CurrentActorResolver;
use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Invitation\Application\Services\EventParticipationInvitationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class EventParticipationInvitationTest extends TestCase
{
    use RefreshDatabase;

    private function user(): User
    {
        return User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
    }

    private function fixture(): array
    {
        config()->set('features.invitations.event_participation', true);
        config()->set('features.invitations.event_trust_recording', false);
        $owner = $this->user();
        $actor = app(CurrentActorResolver::class)->resolve($owner, null);
        $event = Event::factory()->create([
            'organizer_actor_id' => $actor->id, 'type' => EventTypeEnum::TRAINING,
            'status' => EventStatusEnum::PUBLISHED, 'visibility' => EventVisibilityEnum::PUBLIC,
            'starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addHours(2),
            'is_paid' => false, 'participant_cost_minor' => 0, 'max_participants' => 1,
        ]);

        return [$event, $owner, app(EventParticipationInvitationService::class)];
    }

    public function test_interested_is_not_rsvp_and_explicit_acceptance_records_mutual_trust_once(): void
    {
        [$event, $owner, $service] = $this->fixture();
        config()->set('features.invitations.event_trust_recording', true);
        $recipient = $this->user();
        [$record, $token] = $service->issue($event, $owner, $recipient);
        $this->assertSame($record->id, $service->findByToken($token)->id);
        $this->assertHttp(403, fn () => $service->accept($record, $this->user(), true));
        $this->assertNotNull($service->interested($record, $recipient)->interested_at);
        $this->assertDatabaseMissing('event_participants', ['event_id' => $event->id, 'user_id' => $recipient->id]);
        $this->assertDatabaseCount('user_trust_connections', 0);
        $this->assertHttp(422, fn () => $service->accept($record, $recipient));
        $this->assertSame('completed', $service->accept($record, $recipient, true)->status);
        $service->accept($record, $recipient, true);
        $this->assertDatabaseHas('event_participants', ['event_id' => $event->id, 'user_id' => $recipient->id, 'status' => 'confirmed']);
        $this->assertDatabaseCount('user_trust_connections', 2);
        $this->assertSame(1, $record->events()->where('event', 'accepted')->count());
        $this->assertSame(1, $record->events()->where('event', 'completed')->count());
    }

    public function test_full_event_does_not_consume_invitation_or_create_trust(): void
    {
        [$event, $owner, $service] = $this->fixture();
        config()->set('features.invitations.event_trust_recording', true);
        $recipient = $this->user();
        [$record] = $service->issue($event, $owner, $recipient);
        app(JoinEventHandler::class)->handle($event->routeIdentifier(), $this->user());
        try {
            $service->accept($record, $recipient, true);
            $this->fail('A personal invitation cannot bypass capacity.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('participation', $exception->errors());
        }
        $this->assertNull($record->fresh()->accepted_user_id);
        $this->assertDatabaseCount('user_trust_connections', 0);
        $this->assertDatabaseMissing('event_participants', ['event_id' => $event->id, 'user_id' => $recipient->id]);
    }

    public function test_ordinary_self_join_does_not_grant_invitation_trust_and_decline_is_idempotent(): void
    {
        [$event, $owner, $service] = $this->fixture();
        config()->set('features.invitations.event_trust_recording', true);
        $recipient = $this->user();
        [$record] = $service->issue($event, $owner, $recipient);
        app(JoinEventHandler::class)->handle($event->routeIdentifier(), $recipient);
        $this->assertHttp(409, fn () => $service->accept($record, $recipient, true));
        $this->assertDatabaseCount('user_trust_connections', 0);
        $this->assertSame('declined', $service->decline($record, $recipient)->status);
        $service->decline($record->fresh(), $recipient);
        $this->assertSame(1, $record->events()->where('event', 'declined')->count());
        $this->assertDatabaseHas('event_participants', ['event_id' => $event->id, 'user_id' => $recipient->id, 'status' => 'confirmed']);
    }

    public function test_unauthorized_paid_private_past_and_revoked_invites_are_denied(): void
    {
        [$event, $owner, $service] = $this->fixture();
        $recipient = $this->user();
        $this->assertHttp(403, fn () => $service->issue($event, $this->user(), $recipient));
        $event->update(['is_paid' => true]);
        $this->assertHttp(409, fn () => $service->issue($event, $owner, $recipient));
        $event->update(['is_paid' => false, 'visibility' => EventVisibilityEnum::PRIVATE]);
        $this->assertHttp(409, fn () => $service->issue($event, $owner, $recipient));
        $event->update(['visibility' => EventVisibilityEnum::PUBLIC]);
        [$record] = $service->issue($event, $owner, $recipient);
        $service->revoke($record, $owner);
        $this->assertHttp(410, fn () => $service->accept($record, $recipient));
        $event->update(['status' => EventStatusEnum::COMPLETED]);
        $this->assertHttp(409, fn () => $service->issue($event, $owner, $recipient));
    }

    public function test_organizer_send_creates_one_internal_notification_without_reserving_seat(): void
    {
        [$event, $owner] = $this->fixture();
        $recipient = $this->user();
        $recipient->update(['username' => 'invite_search_player']);
        $params = [$event->routeIdentifier()];
        $index = route('events.participation-invitations.index', $params);
        $store = route('events.participation-invitations.store', $params);
        $this->actingAs($recipient)->get($index)->assertForbidden();
        $this->post($store, ['user_id' => $owner->id, 'days' => 7])->assertForbidden();

        $this->actingAs($owner)->get($index.'?query=invite_search_player')
            ->assertOk()->assertSee('invite_search_player');
        $this->getJson($index.'?query=invite_search_player')
            ->assertOk()->assertJsonPath('candidates.0.id', $recipient->id)
            ->assertJsonPath('candidates.0.name', $recipient->nickname ?: $recipient->username);
        $this->actingAs($recipient)->getJson($index.'?query=invite_search_player')->assertForbidden();
        $this->actingAs($owner);
        $this->post($store, ['user_id' => $recipient->id, 'days' => 7])->assertRedirect();
        $record = \App\Modules\Invitation\Domain\Models\AccountInvitation::query()->eventParticipation()->sole();
        $notification = \App\Modules\Notification\Domain\Models\UserNotification::query()
            ->where('user_id', $recipient->id)->where('title', 'Приглашение на мероприятие')->sole();
        $this->assertSame(route('account.invitations.show', $record->public_id, absolute: false), $notification->action_url);
        $this->assertSame(['in_app'], $notification->payload['delivery_channels']);
        $this->assertNotNull($record->sent_at);
        $this->assertSame('sent', $record->progress);
        $this->assertNull($record->accepted_user_id);
        $this->assertDatabaseMissing('event_participants', ['event_id' => $event->id, 'user_id' => $recipient->id]);
        $this->post($store, ['user_id' => $recipient->id, 'days' => 7])->assertStatus(409);
        $this->assertSame(1, \App\Modules\Notification\Domain\Models\UserNotification::query()
            ->where('user_id', $recipient->id)->where('title', 'Приглашение на мероприятие')->count());
        $this->assertSame(1, $record->events()->where('event', 'sent')->count());
        $this->actingAs($recipient)->get($notification->action_url)->assertOk();
        $this->assertNull($record->fresh()->accepted_user_id);
    }

    public function test_recipient_can_decline_when_original_organizer_is_blocked(): void
    {
        [$event, $owner, $service] = $this->fixture();
        $recipient = $this->user();
        [$record] = $service->issue($event, $owner, $recipient);
        $owner->forceFill(['status' => UserStatusEnum::BLOCKED])->save();

        $this->assertHttp(403, fn () => $service->accept($record, $recipient));
        $this->assertSame('declined', $service->decline($record, $recipient)->status);
        $this->assertSame('declined', $service->decline($record, $recipient)->status);
        $this->assertSame(1, $record->events()->where('event', 'declined')->count());
        $this->assertNull($record->fresh()->accepted_user_id);
        $this->assertDatabaseMissing('event_participants', ['event_id' => $event->id, 'user_id' => $recipient->id]);
    }

    public function test_native_game_container_without_child_games_supports_explicit_personal_invitation(): void
    {
        [$event, $owner, $service] = $this->fixture();
        $recipient = $this->user();
        $event->update(['type' => EventTypeEnum::GAME, 'proposed_time_options' => []]);
        $this->assertNull($event->primary_game_id);
        $this->assertTrue($service->canIssue($event, $owner));
        [$record] = $service->issue($event, $owner, $recipient);
        $this->assertDatabaseMissing('event_participants', ['event_id' => $event->id, 'user_id' => $recipient->id]);
        $this->assertSame('completed', $service->accept($record, $recipient)->status);
        $this->assertDatabaseHas('event_participants', ['event_id' => $event->id, 'user_id' => $recipient->id, 'status' => 'confirmed']);
    }

    private function assertHttp(int $status, callable $operation): void
    {
        try {
            $operation();
            $this->fail('Expected operation to be denied.');
        } catch (HttpException $exception) {
            $this->assertSame($status, $exception->getStatusCode());
        }
    }
}
