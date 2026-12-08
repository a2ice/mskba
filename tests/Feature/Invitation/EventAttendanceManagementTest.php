<?php

namespace Tests\Feature\Invitation;

use App\Modules\Event\Domain\Enums\EventStatusEnum;
use App\Modules\Event\Domain\Enums\EventTypeEnum;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Identity\Application\Services\CurrentActorResolver;
use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Invitation\Domain\Models\AccountInvitation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class EventAttendanceManagementTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        config()->set('features.invitations.event_attendance', true);
        $owner = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
        $actor = app(CurrentActorResolver::class)->resolve($owner, null);
        $event = Event::factory()->create([
            'organizer_actor_id' => $actor->id, 'type' => EventTypeEnum::TRAINING,
            'status' => EventStatusEnum::COMPLETED,
            'starts_at' => now()->subHours(3), 'ends_at' => now()->subHour(),
        ]);

        return [$owner, $event];
    }

    public function test_owner_can_issue_rotate_and_revoke_one_individual_invitation(): void
    {
        [$owner, $event] = $this->fixture();
        $id = $event->routeIdentifier();
        $this->actingAs($owner)->get(route('events.attendance-invitations.index', $id))->assertOk();
        $this->post(route('events.attendance-invitations.store', $id), ['days' => 7])
            ->assertRedirect(route('events.attendance-invitations.index', $id))
            ->assertSessionHas('attendance_invitation_issued');
        $issued = session('attendance_invitation_issued');
        $record = AccountInvitation::query()->findOrFail($issued['id']);
        $this->assertSame(hash('sha256', $issued['token']), $record->token_hash);
        $this->get(route('events.attendance-invitations.index', $id))->assertOk()
            ->assertSee(route('attendance-invitations.show', $issued['token']));
        $this->get(route('events.attendance-invitations.index', $id))->assertOk()
            ->assertDontSee($issued['token']);

        $this->post(route('events.attendance-invitations.rotate', [$id, $record->id]))
            ->assertRedirect(route('events.attendance-invitations.index', $id));
        $new = session('attendance_invitation_issued');
        $this->assertSame($record->id, $new['id']);
        $this->assertNotSame($issued['token'], $new['token']);
        $this->get(route('attendance-invitations.show', $issued['token']))->assertNotFound();
        $this->post(route('events.attendance-invitations.revoke', [$id, $record->id]))
            ->assertRedirect(route('events.attendance-invitations.index', $id));
        $this->assertSame('revoked', $record->fresh()->status);
        $this->assertSame(1, AccountInvitation::query()->where('purpose', 'event_attendance')->count());
        $this->assertSame(0, $event->participants()->count());
    }

    public function test_attendance_without_any_games_does_not_require_game_creation(): void
    {
        [$owner, $event] = $this->fixture();
        config()->set('features.invitations.historical_game_corrections', true);
        $id = $event->routeIdentifier();
        $this->actingAs($owner)->get(route('events.attendance-invitations.index', $id))
            ->assertOk()->assertSee('Для добавления фактического участника создавать игры не нужно.')
            ->assertDontSee('Дополнительно: состав и статистика игр');
        $this->post(route('events.attendance-invitations.store', $id), ['days' => 7])
            ->assertRedirect(route('events.attendance-invitations.index', $id));
        $record = AccountInvitation::query()->where('purpose', 'event_attendance')->sole();
        $player = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
        app(\App\Modules\Invitation\Application\Services\EventAttendanceInvitationService::class)
            ->accept($record, $player);
        $this->assertSame('completed', $record->fresh()->status);
        $this->assertDatabaseHas('event_participants', ['event_id' => $event->id, 'user_id' => $player->id, 'status' => 'confirmed']);
        $this->assertSame(0, $event->games()->count());
        $this->assertSame(EventStatusEnum::COMPLETED, $event->fresh()->status);
    }

    public function test_outsider_cannot_list_or_create_and_cross_event_id_is_rejected(): void
    {
        [$owner, $event] = $this->fixture();
        $id = $event->routeIdentifier();
        $outsider = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
        $this->actingAs($outsider)->get(route('events.attendance-invitations.index', $id))->assertForbidden();
        $this->post(route('events.attendance-invitations.store', $id), ['days' => 7])->assertForbidden();
        $this->actingAs($owner)->post(route('events.attendance-invitations.store', $id), ['days' => 7]);
        $record = AccountInvitation::query()->where('purpose', 'event_attendance')->firstOrFail();
        [$anotherOwner, $anotherEvent] = $this->fixture();
        $this->actingAs($anotherOwner)->post(route('events.attendance-invitations.revoke',
            [$anotherEvent->routeIdentifier(), $record->id]))->assertNotFound();
        $this->assertSame('pending', $record->fresh()->status);
        config()->set('features.invitations.event_attendance', false);
        $this->actingAs($owner)->get(route('events.attendance-invitations.index', $id))->assertNotFound();
    }

    public function test_app_management_breadcrumb_uses_event_and_current_page_title(): void
    {
        [$owner, $event] = $this->fixture();
        config()->set('themes.active', 'mskba_app');
        app()->forgetInstance(\App\Presentation\Theming\ThemeResolver::class);
        \Illuminate\Support\Facades\View::replaceNamespace('theme', resource_path('themes/mskba_app/views'));

        $html = $this->actingAs($owner)->get(route('events.attendance-invitations.index', $event->routeIdentifier()))
            ->assertOk()
            ->assertSee('href="'.route('events.show', $event->routeIdentifier()).'"', false)
            ->getContent();
        $this->assertMatchesRegularExpression('~<span\s+aria-current="page"\s*>Фактические участники</span>~u', $html);
        $this->assertDoesNotMatchRegularExpression('~<span\s+aria-current="page"\s*>Страница</span>~u', $html);
    }
}
