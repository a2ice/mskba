<?php

namespace App\Modules\Identity\Presentation\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Identity\Application\UseCases\ActivateProfileAvatarHandler;
use App\Modules\Identity\Application\UseCases\DeleteProfileAvatarHandler;
use App\Modules\Identity\Application\UseCases\SetUserPasswordHandler;
use App\Modules\Identity\Application\UseCases\StoreProfileAvatarHandler;
use App\Modules\Identity\Domain\Models\Profile;
use App\Modules\Identity\Presentation\Http\Requests\StoreAccountAvatarRequest;
use App\Modules\Identity\Presentation\Http\Requests\UpdateAccountPasswordRequest;
use App\Modules\Media\Domain\Models\Media;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use RuntimeException;

final class MobileAccountSettingsController extends Controller
{
    public function password(UpdateAccountPasswordRequest $request, SetUserPasswordHandler $handler): JsonResponse
    {
        $data = $request->validated();
        $handler->handle($request->user()->canonical(), $data['current_password'] ?? null, $data['password']);

        return response()->json(['message' => 'Пароль сохранён.', 'requires_password_change' => false]);
    }

    public function avatars(Request $request): JsonResponse
    {
        return $this->avatarResponse($request->user()->canonical()->profile);
    }

    public function upload(StoreAccountAvatarRequest $request, StoreProfileAvatarHandler $handler): JsonResponse
    {
        $profile = $this->profile($request);
        $path = $request->file('avatar')?->getRealPath();
        $contents = is_string($path) ? file_get_contents($path) : false;
        abort_unless(is_string($contents), 422, 'Не удалось прочитать изображение.');

        try {
            $handler->handle($profile, $contents);
        } catch (InvalidArgumentException|RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return $this->avatarResponse($profile, 201);
    }

    public function activate(Request $request, int $avatar, ActivateProfileAvatarHandler $handler): JsonResponse
    {
        $profile = $this->profile($request);
        $handler->handle($profile, $avatar);

        return $this->avatarResponse($profile);
    }

    public function delete(Request $request, int $avatar, DeleteProfileAvatarHandler $handler): JsonResponse
    {
        $profile = $this->profile($request);
        $handler->handle($profile, $avatar);

        return $this->avatarResponse($profile);
    }

    private function profile(Request $request): Profile
    {
        $profile = $request->user()->canonical()->profile;
        abort_unless($profile !== null, 404, 'Профиль пользователя не найден.');

        return $profile;
    }

    private function avatarResponse(?Profile $profile, int $status = 200): JsonResponse
    {
        $avatars = $profile?->avatars()->get() ?? collect();
        $active = $avatars->first(fn (Media $avatar): bool => $avatar->is_featured);

        return response()->json(['data' => [
            'avatar_url' => $active === null ? null : url($active->publicUrl()),
            'avatars' => $avatars->map(fn (Media $avatar): array => [
                'id' => (int) $avatar->id,
                'url' => url($avatar->publicUrl()),
                'is_featured' => (bool) $avatar->is_featured,
            ])->values()->all(),
        ]], $status);
    }
}
