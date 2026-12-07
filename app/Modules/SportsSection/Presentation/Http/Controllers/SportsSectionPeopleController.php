<?php

namespace App\Modules\SportsSection\Presentation\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Contract\Domain\Models\ContractMembership;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\SportsSection\Application\UseCases\ManageSectionCoachHandler;
use App\Modules\SportsSection\Application\UseCases\ManageSectionTraineeHandler;
use App\Modules\SportsSection\Domain\Enums\SportsSectionPermissionEnum;
use App\Modules\SportsSection\Domain\Exceptions\SportsSectionException;
use App\Modules\SportsSection\Domain\Models\SectionTraineeMembership;
use App\Modules\SportsSection\Domain\Models\SportsSection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class SportsSectionPeopleController extends Controller
{
    public function addCoach(Request $request, SportsSection $sportsSection, ManageSectionCoachHandler $handler): RedirectResponse
    {
        $data = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'contract_name' => ['nullable', 'string', 'min:2', 'max:150'],
            'expires_at' => ['nullable', 'date', 'after:now'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'permissions' => ['array'],
            'permissions.*' => [Rule::enum(SportsSectionPermissionEnum::class)],
        ]);
        $permissions = collect($data['permissions'] ?? [])->map(fn (string $value) => SportsSectionPermissionEnum::from($value))->all();

        return $this->execute(
            fn () => $handler->add(
                $sportsSection, User::findOrFail($data['user_id']), $request->user(), $permissions,
                $data['contract_name'] ?? null, $data['expires_at'] ?? null, $data['notes'] ?? null,
            ),
            'Приглашение тренеру отправлено.',
        );
    }

    public function permissions(Request $request, SportsSection $sportsSection, ContractMembership $membership, ManageSectionCoachHandler $handler): RedirectResponse
    {
        $data = $request->validate(['permissions' => ['array'], 'permissions.*' => [Rule::enum(SportsSectionPermissionEnum::class)]]);
        $permissions = collect($data['permissions'] ?? [])->map(fn (string $value) => SportsSectionPermissionEnum::from($value))->all();

        return $this->execute(fn () => $handler->permissions($sportsSection, $membership, $request->user(), $permissions), 'Права тренера обновлены.');
    }

    public function headCoach(Request $request, SportsSection $sportsSection, ContractMembership $membership, ManageSectionCoachHandler $handler): RedirectResponse
    {
        return $this->execute(fn () => $handler->transferHeadCoach($sportsSection, $membership, $request->user()), 'Главный тренер изменён.');
    }

    public function removeCoach(Request $request, SportsSection $sportsSection, ContractMembership $membership, ManageSectionCoachHandler $handler): RedirectResponse
    {
        return $this->execute(fn () => $handler->remove($sportsSection, $membership, $request->user()), 'Тренер отключён.');
    }

    public function addTrainee(Request $request, SportsSection $sportsSection, ManageSectionTraineeHandler $handler): RedirectResponse
    {
        $data = $request->validate(['user_id' => ['required', 'integer', 'exists:users,id'], 'notes' => ['nullable', 'string', 'max:2000']]);

        return $this->execute(fn () => $handler->activate($sportsSection, User::findOrFail($data['user_id']), $request->user(), $data['notes'] ?? null), 'Тренируемый добавлен.');
    }

    public function inviteTrainee(Request $request, SportsSection $sportsSection,
        \App\Modules\Invitation\Application\Services\SectionTraineeInvitationService $invitations,
        \App\Modules\Identity\Application\Services\SearchDiscoverableUsers $search): RedirectResponse
    {
        abort_unless($invitations->enabled(), 404);
        abort_unless($invitations->canIssue($sportsSection, $request->user()), 403);
        $data = $request->validate(['user_id' => ['required', 'integer', 'min:1'], 'days' => ['required', 'integer', 'between:1,30']]);
        $target = $search->findVisibleById($request->user(), (int) $data['user_id'],
            \App\Modules\Identity\Domain\Enums\UserPrivacySettingTypeEnum::GROUP_INVITATIONS,
            \App\Modules\Identity\Domain\Enums\UserStatusEnum::CONFIRMED);
        abort_unless($target !== null, 403);
        $record = $invitations->issue($sportsSection, $request->user(), $target, (int) $data['days']);

        return redirect()->route('account.invitations.show', $record->public_id)
            ->with('status', 'Приглашение игроку отправлено. Он будет зачислен только после принятия.');
    }

    public function deactivateTrainee(Request $request, SportsSection $sportsSection, SectionTraineeMembership $membership, ManageSectionTraineeHandler $handler): RedirectResponse
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:2000']]);

        return $this->execute(fn () => $handler->deactivate($sportsSection, $membership, $request->user(), $data['reason'] ?? null), 'Тренируемый переведён в неактивные.');
    }

    private function execute(callable $action, string $message): RedirectResponse
    {
        try {
            $action();

            return back()->with('status', $message);
        } catch (SportsSectionException $exception) {
            return back()->withErrors(['section' => $exception->getMessage()]);
        }
    }
}
