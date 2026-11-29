<?php

namespace App\Modules\Identity\Application\UseCases;

use App\Modules\Identity\Application\Services\UserDeletionContactRelease;
use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Enums\UserSystemRoleEnum;
use App\Modules\Identity\Domain\Exceptions\UserCannotBeChangedException;
use App\Modules\Identity\Domain\Models\User;
use Illuminate\Support\Facades\DB;

final class AdminBulkChangeUserDeletionStateHandler
{
    /** @param array<int> $userIds */
    public function delete(?User $actor, array $userIds): int
    {
        $actor = $actor?->canonical();
        $this->assertSuperadmin($actor);

        return DB::transaction(function () use ($actor, $userIds): int {
            $release = app(UserDeletionContactRelease::class);
            $snapshot = $release->lockOwnership($userIds);
            $users = User::query()->whereKey($userIds)->orderBy('id')->lockForUpdate()->get();

            if ($users->count() !== count(array_unique(array_map('intval', $userIds)))) {
                throw new UserCannotBeChangedException('Один из выбранных аккаунтов не найден.');
            }

            foreach ($users as $user) {
                $canonical = $user->canonical();

                if ((int) $canonical->id === (int) $actor->id) {
                    throw new UserCannotBeChangedException('Нельзя удалить собственный аккаунт или его alias.');
                }

                if (in_array($user->system_role, [UserSystemRoleEnum::SUPERADMIN, UserSystemRoleEnum::SYSTEM], true)) {
                    throw new UserCannotBeChangedException('Удаление системного аккаунта или суперадминистратора запрещено.');
                }

                if ($user->canonical_user_id !== null || $user->aliases()->withTrashed()->exists()) {
                    throw new UserCannotBeChangedException(
                        'Аккаунты, участвующие в canonical identity, нельзя удалять через обычную админку. Сначала требуется отдельное безопасное разъединение identity.',
                    );
                }
            }

            $release->releaseLocked($userIds, $snapshot);

            $users->each(function (User $user): void {
                // Administrative deletion never grants self-service restoration.
                $user->forceFill(['self_deleted_at' => null, 'remember_token' => null])->save();
                $user->tokens()->delete();
                $user->delete();
            });

            return $users->count();
        }, 3);
    }

    /** @param array<int> $userIds */
    public function restore(?User $actor, array $userIds): int
    {
        $actor = $actor?->canonical();
        $this->assertSuperadmin($actor);

        return DB::transaction(function () use ($actor, $userIds): int {
            $users = User::query()->onlyTrashed()->whereKey($userIds)->orderBy('id')->lockForUpdate()->get();
            if ($users->count() !== count(array_unique(array_map('intval', $userIds)))) {
                throw new UserCannotBeChangedException('Один из выбранных аккаунтов не найден.');
            }

            foreach ($users as $user) {
                if ((int) $actor->id === (int) $user->id
                    || in_array($user->system_role, [UserSystemRoleEnum::SUPERADMIN, UserSystemRoleEnum::SYSTEM], true)
                    || $user->canonical_user_id !== null || $user->aliases()->withTrashed()->exists()) {
                    throw new UserCannotBeChangedException('Восстановление этого аккаунта недоступно.');
                }
            }

            $users->each(function (User $user): void {
                $user->forceFill([
                    'self_deleted_at' => null,
                    'status' => $user->isBlocked() ? UserStatusEnum::BLOCKED : UserStatusEnum::UNCONFIRMED,
                ]);
                $user->restore();
            });

            return $users->count();
        });
    }

    private function assertSuperadmin(?User $actor): void
    {
        if (! $actor?->isConfirmed() || ! $actor->hasSystemRole(UserSystemRoleEnum::SUPERADMIN)) {
            throw new UserCannotBeChangedException('Доступ запрещен.');
        }
    }
}
