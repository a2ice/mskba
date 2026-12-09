<?php

namespace Tests\Feature\Event;

use App\Modules\Event\Application\Services\EventParticipationInvoiceService;
use App\Modules\Event\Application\UseCases\SetEventClosureHandler;
use App\Modules\Event\Domain\Enums\EventParticipationInvoiceStatusEnum;
use App\Modules\Invitation\Application\Services\EventParticipationInvitationService;
use App\Modules\Event\Domain\Enums\EventStatusEnum;
use App\Modules\Event\Domain\Enums\EventTypeEnum;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Identity\Application\Services\CurrentActorResolver;
use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Invitation\Application\Services\EventAttendanceInvitationService;
use App\Modules\Social\Application\Services\SocialWallService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class EventClosureTest extends TestCase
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
            'organizer_actor_id' => $actor->id,
            'type' => EventTypeEnum::TRAINING,
            'status' => EventStatusEnum::PUBLISHED,
            'starts_at' => now()->subHours(3),
            'ends_at' => now()->subHour(),
            'max_participants' => 1,
            'is_paid' => false,
            'participant_cost_minor' => 0,
        ]);

        return [$owner, $actor, $event->refresh()];
    }

    public function test_closure_is_distinct_from_completion_and_irreversibly_revokes_pending_links(): void
    {
        [$owner, $actor, $event] = $this->fixture();
        $attendance = app(EventAttendanceInvitationService::class);
        $closure = app(SetEventClosureHandler::class);
        $player = $this->user();
        $other = $this->user();

        $this->assertTrue($event->hasEnded());
        $this->assertFalse($event->isClosed());
        [$accepted] = $attendance->issue($event, $owner);
        $attendance->accept($accepted, $player);
        [$pending] = $attendance->issue($event, $owner);
        $wall = app(SocialWallService::class);
        $this->assertTrue($wall->canReactToEvent($event, $player));

        $closed = $closure->handle($event->routeIdentifier(), $actor, true);
        $this->assertTrue($closed->isClosed());
        $this->assertSame((int) $actor->id, $closed->closed_by_actor_id);
        $this->assertSame(EventStatusEnum::PUBLISHED, $closed->status);
        $this->assertSame('completed', $accepted->fresh()->status);
        $this->assertSame('revoked', $pending->fresh()->status);
        $this->assertSame('event_closed', $pending->events()->where('event', 'revoked')->firstOrFail()->details['reason']);
        $this->assertFalse($wall->canReactToEvent($closed, $player));
        $this->assertFalse($wall->canCommentOnEvent($closed, $player, true));
        $this->assertHttp(410, fn () => $attendance->accept($pending, $other));
        $this->assertHttp(409, fn () => $attendance->issue($closed, $owner));
        $this->assertDatabaseMissing('event_participants', ['event_id' => $event->id, 'user_id' => $other->id]);

        $closure->handle($event->routeIdentifier(), $actor, true);
        $this->assertSame(1, $pending->events()->where('event', 'revoked')->count());

        $reopened = $closure->handle($event->routeIdentifier(), $actor, false);
        $this->assertFalse($reopened->isClosed());
        $this->assertTrue($reopened->hasEnded());
        $this->assertSame('revoked', $pending->fresh()->status);
        $this->assertHttp(410, fn () => $attendance->accept($pending, $other));
        $this->assertTrue($wall->canReactToEvent($reopened, $player));
        [$new] = $attendance->issue($reopened, $owner);
        $this->assertSame('completed', $attendance->accept($new, $other)->status);
    }

    public function test_closure_requires_current_authority_and_actual_end(): void
    {
        [, $actor, $event] = $this->fixture();
        $otherActor = app(CurrentActorResolver::class)->resolve($this->user(), null);
        $closure = app(SetEventClosureHandler::class);
        $this->assertHttp(403, fn () => $closure->handle($event->routeIdentifier(), $otherActor, true));
        $event->update(['starts_at' => now()->addHour(), 'ends_at' => now()->addHours(2)]);
        $this->assertHttp(409, fn () => $closure->handle($event->routeIdentifier(), $actor, true));
        $this->assertFalse($event->fresh()->isClosed());
    }

    public function test_closure_revokes_ordinary_invitations_and_preserves_expired_history(): void
    {
        [$owner, $actor, $event] = $this->fixture();
        $event->update(['starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addHours(2)]);
        $invitations = app(EventParticipationInvitationService::class);
        $recipient = $this->user();
        [$pending] = $invitations->issue($event, $owner, $recipient);
        [$expired] = $invitations->issue($event, $owner);
        // Model the agreed future expiry policy without changing the existing issue path yet.
        $event->update(['starts_at' => now()->subHours(3), 'ends_at' => now()->subHour()]);
        $expired->forceFill(['expires_at' => now()->subMinute()])->save();
        $closure = app(SetEventClosureHandler::class);
        $closed = $closure->handle($event->routeIdentifier(), $actor, true);

        $this->assertSame('revoked', $pending->fresh()->status);
        $this->assertSame('expired', $expired->fresh()->effectiveStatus());
        $this->assertHttp(410, fn () => $invitations->decline($pending->fresh(), $recipient));
        $this->assertFalse($invitations->canSend($closed, $owner));
        $closure->handle($event->routeIdentifier(), $actor, false);
        $this->assertHttp(410, fn () => $invitations->decline($pending->fresh(), $recipient));
    }

    public function test_invoices_can_be_issued_and_settled_after_closure(): void
    {
        [$owner, $actor, $event] = $this->fixture();
        $event->update(['is_paid' => true, 'participant_cost_minor' => 130000, 'total_cost_minor' => 130000]);
        $player = $this->user();
        $attendance = app(EventAttendanceInvitationService::class);
        [$invitation] = $attendance->issue($event, $owner);
        $attendance->accept($invitation, $player);
        $this->assertDatabaseCount('event_participation_invoices', 0);
        $closed = app(SetEventClosureHandler::class)->handle($event->routeIdentifier(), $actor, true);

        $invoices = app(EventParticipationInvoiceService::class);
        $invoice = $invoices->issue($closed, $actor, $player);
        $this->assertSame(130000, $invoice->amount_minor);
        $this->assertSame(EventParticipationInvoiceStatusEnum::ISSUED, $invoice->status);
        $invoices->settle($closed, $actor, $invoice->public_id, EventParticipationInvoiceStatusEnum::PAID);
        $this->assertSame(EventParticipationInvoiceStatusEnum::PAID, $invoice->fresh()->status);
        $this->assertTrue($closed->fresh()->isClosed());
        $this->assertDatabaseCount('wallet_operations', 0);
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
