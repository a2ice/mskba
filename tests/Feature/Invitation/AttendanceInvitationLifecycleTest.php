<?php

namespace Tests\Feature\Invitation;

use App\Modules\Event\Domain\Enums\EventParticipantRoleEnum;
use App\Modules\Event\Domain\Enums\EventParticipantStatusEnum;
use App\Modules\Event\Domain\Enums\EventStatusEnum;
use App\Modules\Event\Domain\Enums\EventTypeEnum;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Event\Domain\Models\EventParticipant;
use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Invitation\Application\Services\InvitationLifecycle;
use App\Modules\Invitation\Application\Services\InvitationRecipientAccess;
use App\Modules\Invitation\Domain\Models\AccountInvitation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class AttendanceInvitationLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        $event = Event::factory()->create([
            'type' => EventTypeEnum::TRAINING,
            'status' => EventStatusEnum::COMPLETED,
            'starts_at' => now()->subHours(3), 'ends_at' => now()->subHour(),
            'max_participants' => 1,
        ]);
        $issuer = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
        $recipient = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
        $token = bin2hex(random_bytes(32));
        $record = AccountInvitation::query()->create([
            'public_id' => (string) Str::uuid(), 'token_hash' => hash('sha256', $token),
            'created_by_user_id' => $issuer->id, 'category' => 'user', 'purpose' => 'event_attendance',
            'scope_type' => 'event', 'scope_id' => $event->id, 'recipient_mode' => 'single_use_link',
            'recipient_user_id' => null, 'contact_type' => null, 'contact_value' => null,
            'role' => null, 'title' => 'Фактическое участие', 'status' => 'pending',
            'progress' => 'created', 'expires_at' => now()->addDay(),
        ]);

        return [$event, $recipient, $record, $token];
    }

    private function participant(Event $event, User $recipient): EventParticipant
    {
        return $event->participants()->create([
            'user_id' => $recipient->id, 'role' => EventParticipantRoleEnum::PARTICIPANT,
            'status' => EventParticipantStatusEnum::CONFIRMED, 'participation_roles' => ['player'],
            'confirmation_version' => $event->participation_confirmation_version,
            'joined_at' => now(),
        ]);
    }

    public function test_individual_link_is_not_contact_proof_and_only_completes_after_domain_result(): void
    {
        [$event, $recipient, $record, $token] = $this->fixture();
        $lifecycle = app(InvitationLifecycle::class);
        $this->assertTrue($record->isEventAttendance());
        $this->assertFalse(app(InvitationRecipientAccess::class)->matchesVerifiedIdentity($record->descriptor()->recipient, $recipient));
        $this->get(route('account-invitations.show', $token))->assertNotFound();
        $lifecycle->seen($record);
        $this->assertNull($record->fresh()->accepted_user_id);

        DB::transaction(function () use ($event, $recipient, $record, $lifecycle): void {
            $locked = Event::query()->lockForUpdate()->findOrFail($event->id);
            User::query()->whereKey($recipient->id)->lockForUpdate()->firstOrFail();
            $participant = $this->participant($locked, $recipient);
            $result = $lifecycle->completeAttendance($record, $recipient, $participant);
            $this->assertSame('completed', $result->status);
            $this->assertSame($recipient->id, (int) $result->accepted_user_id);
            $this->assertNull($result->contact_verified_at);
            $this->assertSame($result->id, $lifecycle->completeAttendance($record, $recipient, $participant)->id);
        });
        $this->assertSame(1, $record->events()->where('event', 'accepted')->count());
        $this->assertSame(1, $record->events()->where('event', 'completed')->count());
        $this->assertSame(EventStatusEnum::COMPLETED, $event->fresh()->status);

        $other = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
        try {
            DB::transaction(function () use ($event, $other, $record, $lifecycle): void {
                $locked = Event::query()->lockForUpdate()->findOrFail($event->id);
                User::query()->whereKey($other->id)->lockForUpdate()->firstOrFail();
                $lifecycle->completeAttendance($record, $other, $this->participant($locked, $other));
            });
            $this->fail('An individual invitation cannot be consumed by a second identity.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        $this->assertDatabaseMissing('event_participants', ['event_id' => $event->id, 'user_id' => $other->id]);
    }

    public function test_expired_link_rolls_back_domain_result(): void
    {
        [$event, $recipient, $record] = $this->fixture();
        $this->travel(2)->days();
        try {
            DB::transaction(function () use ($event, $recipient, $record): void {
                $locked = Event::query()->lockForUpdate()->findOrFail($event->id);
                User::query()->whereKey($recipient->id)->lockForUpdate()->firstOrFail();
                app(InvitationLifecycle::class)->completeAttendance($record, $recipient, $this->participant($locked, $recipient));
            });
            $this->fail('An expired link cannot record attendance.');
        } catch (HttpException $exception) {
            $this->assertSame(410, $exception->getStatusCode());
        }
        $this->assertNull($record->fresh()->accepted_user_id);
        $this->assertDatabaseMissing('event_participants', ['event_id' => $event->id, 'user_id' => $recipient->id]);
    }
}
