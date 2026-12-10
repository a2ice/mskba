<?php

namespace App\Http\Controllers\Backoffice;

use App\Filament\Backoffice\Resources\UserDuplicates\UserDuplicateResource;
use App\Modules\Identity\Application\Services\UserDuplicateResolutionAttemptLogger;
use App\Modules\Identity\Application\UseCases\ResolveUserDuplicateHandler;
use App\Modules\Identity\Domain\Models\UserDuplicate;
use Filament\Notifications\Notification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

final class PrivilegedDuplicateMergeController
{
    public function __invoke(Request $request, UserDuplicate $candidate, ResolveUserDuplicateHandler $merge): RedirectResponse
    {
        abort_unless(UserDuplicateResource::canView($candidate), 403);
        $primaryId = UserDuplicateResource::privilegedPrimaryId($candidate);
        abort_unless($primaryId !== null, 403);
        $password = $request->input('current_password');
        if (! $request->boolean('confirm_merge') || ! is_string($password) || strlen($password) > 1024) {
            return redirect()->to(UserDuplicateResource::getUrl('privileged-merge', ['record' => $candidate], panel: 'backoffice'))
                ->with('privileged_merge_error', 'Подтвердите операцию и введите собственный пароль.');
        }
        try {
            $merge->merge($candidate, $primaryId, $request->user(), privilegedConfirmed: true, currentPassword: $password);
        } catch (InvalidArgumentException $exception) {
            app(UserDuplicateResolutionAttemptLogger::class)->mergeFailed($candidate, $request, 'domain', $exception->getMessage());

            return redirect()->to(UserDuplicateResource::getUrl('privileged-merge', ['record' => $candidate], panel: 'backoffice'))
                ->with('privileged_merge_error', $exception->getMessage());
        }

        Notification::make()->success()->title('Аккаунты объединены')->send();

        return redirect()->to(UserDuplicateResource::getUrl('index', panel: 'backoffice'));
    }
}
