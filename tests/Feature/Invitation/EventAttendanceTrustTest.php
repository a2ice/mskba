<?php

namespace Tests\Feature\Invitation;

use App\Modules\Event\Domain\Enums\EventStatusEnum;
use App\Modules\Event\Domain\Enums\EventTypeEnum;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Identity\Application\Services\CurrentActorResolver;
use App\Modules\Identity\Application\Services\UserConnectionAccessService;
use App\Modules\Identity\Application\Services\UserTrustConnectionLifecycle;
use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Enums\UserSystemRoleEnum;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Identity\Domain\Models\UserTrustConnection;
use App\Modules\Invitation\Application\Services\EventAttendanceInvitationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class EventAttendanceTrustTest extends TestCase
{
    use RefreshDatabase;

    private function user(array $attributes = []): User
    {
        return User::factory()->create(['status' => UserStatusEnum::CONFIRMED, ...$attributes]);
    }

    private function fixture(): array
    {
        config()->set('features.invitations.event_trust_recording', true);
        $owner = $this->user();
        $recipient = $this->user();
        $actor = app(CurrentActorResolver::class)->resolve($owner, null);
        $event = Event::factory()->create([
            'organizer_actor_id' => $actor->id, 'type' => EventTypeEnum::TRAINING,
            'status' => EventStatusEnum::COMPLETED,
            'starts_at' => now()->subHours(3), 'ends_at' => now()->subHour(),
        ]);

        return [$event, $owner, $recipient, app(EventAttendanceInvitationService::class)];
    }

    public function test_actual_acceptance_records_both_organizer_directions_once_without_activating_access(): void
    {
        [$event, $owner, $recipient, $service] = $this->fixture();
        // An authorized issuer distinct from the organizer must not become
        // the subject of mutual trust merely by generating the invitation.
        $delegate = $this->user(['system_role' => UserSystemRoleEnum::SUPERADMIN]);
        [$record] = $service->issue($event, $delegate);
        $this->assertDatabaseCount('user_trust_connections', 0);
        try {
            $service->accept($record, $recipient);
            $this->fail('Trust policy acknowledgment required before acceptance.');
        } catch (HttpException $exception) {
            $this->assertSame(422, $exception->getStatusCode());
        }
        $this->assertNull($record->fresh()->accepted_user_id);
        $this->assertSame('completed', $service->accept($record, $recipient, true)->status);
        $service->accept($record, $recipient, true);
        $this->assertDatabaseCount('user_trust_connections', 2);
        $this->assertDatabaseCount('user_trust_connection_events', 2);
        foreach ([[$owner, $recipient], [$recipient, $owner]] as [$from, $to]) {
            $edge = UserTrustConnection::query()->where('owner_user_id', $from->id)
                ->where('trusted_user_id', $to->id)->sole();
            $this->assertSame($record->id, $edge->events()->sole()->source_id);
            $this->assertFalse(app(UserConnectionAccessService::class)->allows($from, $to));
        }
        $this->assertDatabaseMissing('user_trust_connections', ['owner_user_id' => $delegate->id]);
    }

    public function test_removed_connection_is_not_restored_by_new_event_acceptance(): void
    {
        [$event, $owner, $recipient, $service] = $this->fixture();
        [$first] = $service->issue($event, $owner);
        $service->accept($first, $recipient, true);
        $trust = app(UserTrustConnectionLifecycle::class);
        $this->assertTrue($trust->remove($owner, $recipient));

        $another = Event::factory()->create([
            'organizer_actor_id' => $event->organizer_actor_id, 'type' => EventTypeEnum::TRAINING,
            'status' => EventStatusEnum::COMPLETED,
            'starts_at' => now()->subDays(2), 'ends_at' => now()->subDay(),
        ]);
        [$second] = $service->issue($another, $owner);
        $this->assertSame('completed', $service->accept($second, $recipient, true)->status);
        $this->assertTrue($trust->inspect($owner, $recipient)->hasRemoval);
        $this->assertTrue($trust->inspect($recipient, $owner)->hasRecordedConnection);
        $this->assertDatabaseCount('user_trust_connections', 2);
        $this->assertSame('suppressed', $second->events()->where('event', 'trust_recording_result')->sole()->details['result']);
    }

    public function test_default_off_keeps_acceptance_independent_from_trust_recording(): void
    {
        [$event, $owner, $recipient, $service] = $this->fixture();
        config()->set('features.invitations.event_trust_recording', false);
        [$record] = $service->issue($event, $owner);
        $this->assertSame('completed', $service->accept($record, $recipient)->status);
        $this->assertDatabaseCount('user_trust_connections', 0);
    }
}
