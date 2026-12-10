<?php

namespace App\Http\Controllers\Backoffice;

use App\Filament\Backoffice\Resources\UserDuplicates\UserDuplicateResource;
use App\Modules\Identity\Application\Services\ManualIdentityGroupMerge;
use Filament\Notifications\Notification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

final class ManualGroupMergeController
{
    public function __invoke(Request $request, ManualIdentityGroupMerge $merge): RedirectResponse
    {
        abort_unless(UserDuplicateResource::canViewAny(), 403);
        $index = UserDuplicateResource::getUrl('index', panel: 'backoffice');
        $returnUrl = $index;
        $token = $request->input('selection');
        $reason = $request->input('reason');
        $password = $request->input('current_password');
        try {
            if (! is_string($token) || strlen($token) > 16000 || ! is_string($reason)
                || ($password !== null && (! is_string($password) || strlen($password) > 1024))) {
                throw new InvalidArgumentException('Некорректное подтверждение объединения.');
            }
            $selection = $merge->selection($request->user(), $token);
            $returnUrl = UserDuplicateResource::getUrl('manual-merge', [
                'users' => $selection['ids'], 'primary' => $selection['primary'],
            ], panel: 'backoffice');
            $merge->execute($request->user(), $token, $reason, $request->boolean('confirm_merge'), $request->boolean('confirm_privileged'), $password);
        } catch (InvalidArgumentException $exception) {
            Notification::make()->danger()->title('Объединение не выполнено')->body($exception->getMessage())->send();

            return redirect()->to($returnUrl)->with('manual_merge_error', $exception->getMessage());
        }
        Notification::make()->success()->title('Аккаунты объединены')->send();

        return redirect()->to($index);
    }
}
