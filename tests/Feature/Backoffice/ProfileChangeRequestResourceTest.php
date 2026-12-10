<?php

namespace Tests\Feature\Backoffice;

use App\Filament\Backoffice\Resources\ProfileChangeRequests\Pages\ListProfileChangeRequests;
use App\Filament\Backoffice\Resources\ProfileChangeRequests\Pages\ViewProfileChangeRequest;
use App\Filament\Backoffice\Resources\ProfileChangeRequests\ProfileChangeRequestResource as Resource;
use App\Modules\Identity\Application\Services\ProfileChangeRequestService;
use App\Modules\Identity\Domain\Enums\UserGenderEnum;
use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Enums\UserSystemRoleEnum as Role;
use App\Modules\Identity\Domain\Models\ProfileChangeRequest;
use App\Modules\Identity\Domain\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

final class ProfileChangeRequestResourceTest extends TestCase
{
    use RefreshDatabase;

    private function account(Role $role = Role::USER): User
    {
        $user = User::factory()->create(['system_role' => $role, 'status' => UserStatusEnum::CONFIRMED]);
        $user->createProfile(['first_name' => 'Мария', 'last_name' => 'Иванова',
            'birth_date' => '2000-05-20', 'gender' => UserGenderEnum::FEMALE]);

        return $user;
    }

    private function reviewer(User $user): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('backoffice'));
    }

    private function submit(User $user): ProfileChangeRequest
    {
        $service = app(ProfileChangeRequestService::class);

        return $service->submit($user, array_replace($service->snapshot($user->profile), [
            'first_name' => 'Анна',
        ]), 'Исправляю ошибку в имени.');
    }

    private function page(ProfileChangeRequest $request)
    {
        return Livewire::test(ViewProfileChangeRequest::class, ['record' => $request->getRouteKey()]);
    }

    public function test_visible_queue_details_and_approval_reuse_domain_service(): void
    {
        $reviewer = $this->account(Role::SUPERADMIN);
        $applicant = $this->account();
        $request = $this->submit($applicant);
        $this->reviewer($reviewer);

        $this->assertSame('1', Resource::getNavigationBadge());
        $this->get(Resource::getUrl('index'))->assertOk();
        Livewire::test(ListProfileChangeRequests::class)->assertCanSeeTableRecords([$request]);
        $this->get(Resource::getUrl('view', ['record' => $request]))->assertOk()
            ->assertSee('Мария → Анна')->assertSee('Исправляю ошибку в имени.');
        $this->assertSame('Мария', $applicant->profile->fresh()->first_name);

        $this->page($request)->callAction('approve')->assertHasNoActionErrors();
        $this->assertSame(ProfileChangeRequest::APPROVED, $request->fresh()->status);
        $this->assertSame('Анна', $applicant->profile->fresh()->first_name);
        $this->assertDatabaseHas('profile_change_request_events', [
            'profile_change_request_id' => $request->id, 'actor_user_id' => $reviewer->id, 'action' => 'approve',
        ]);
        $this->assertDatabaseHas('user_notifications', ['user_id' => $applicant->id, 'title' => 'Заявка на изменение профиля одобрена']);
        $this->assertNull(Resource::getNavigationBadge());
    }

    public function test_reject_block_and_unblock_keep_original_profile_and_audit(): void
    {
        $reviewer = $this->account(Role::SUPERADMIN);
        $applicant = $this->account();
        $request = $this->submit($applicant);
        $this->reviewer($reviewer);

        $this->page($request)->callAction('reject', data: ['review_reason' => ''])->assertHasActionErrors(['review_reason']);
        $this->assertSame(ProfileChangeRequest::PENDING, $request->fresh()->status);
        $this->page($request)->callAction('reject', data: ['review_reason' => 'Нужны уточнения.'])->assertHasNoActionErrors();
        $this->assertSame(ProfileChangeRequest::REJECTED, $request->fresh()->status);
        $next = $this->submit($applicant);
        $this->page($next)->callAction('block', data: ['review_reason' => 'Требуется проверка.'])->assertHasNoActionErrors();
        $this->assertSame(ProfileChangeRequest::BLOCKED, $next->fresh()->status);
        $this->page($next)->callAction('unblock')->assertHasNoActionErrors();
        $this->assertSame(ProfileChangeRequest::REJECTED, $next->fresh()->status);
        $this->assertNotNull($next->fresh()->unblocked_at);
        $this->assertSame('Мария', $applicant->profile->fresh()->first_name);
        $this->assertSame(['submit', 'block', 'unblock'], $next->events()->orderBy('id')->pluck('action')->all());
    }

    public function test_stale_snapshot_cannot_be_approved(): void
    {
        $reviewer = $this->account(Role::SUPERADMIN);
        $applicant = $this->account();
        $request = $this->submit($applicant);
        $applicant->profile->update(['first_name' => 'Другое']);
        $this->reviewer($reviewer);
        $this->page($request)->callAction('approve');
        $this->assertSame(ProfileChangeRequest::PENDING, $request->fresh()->status);
        $this->assertSame('Другое', $applicant->profile->fresh()->first_name);
        $this->assertDatabaseMissing('profile_change_request_events', ['profile_change_request_id' => $request->id, 'action' => 'approve']);
    }

    public function test_cursor_self_and_revoked_permission_do_not_leak_requests(): void
    {
        $old = $this->submit($this->account());
        $reviewer = $this->account(Role::SUPERADMIN);
        $new = $this->submit($this->account());
        $own = $this->submit($reviewer);
        $this->reviewer($reviewer);

        $this->assertSame([$new->id], Resource::getEloquentQuery()->pluck('id')->all());
        $this->assertFalse(Resource::canView($old));
        $this->assertFalse(Resource::canView($own));
        $this->get(Resource::getUrl('view', ['record' => $old]))->assertNotFound();

        $this->reviewer($this->account());
        $this->assertFalse(Resource::canViewAny());
        $this->assertSame(0, Resource::getEloquentQuery()->count());
        $this->assertNull(Resource::getNavigationBadge());
        $this->get(Resource::getUrl('index'))->assertForbidden();
    }
}
