<?php

namespace App\Modules\Identity\Application\UseCases;

use App\Modules\Audit\Domain\Models\AuditLog;
use App\Modules\Identity\Application\Services\CurrentActorResolver;
use App\Modules\Identity\Application\Services\UserDeletionContactRelease;
use App\Modules\Identity\Application\Services\UserDeletionObligationGuard;
use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Enums\UserSystemRoleEnum;
use App\Modules\Identity\Domain\Exceptions\UserCannotBeChangedException;
use App\Modules\Identity\Domain\Models\User;
use Illuminate\Support\Facades\DB;

final class AdminBulkChangeUserDeletionStateHandler
{
    /** @param array<int> $userIds */
    public function delete(?User $actor, array $userIds, ?string $reason = null): int
    {
        $actor = $actor?->canonical()?->fresh();
        $this->assertSuperadmin($actor);
        $reason = $this->reason($reason);

        return DB::transaction(function () use ($actor, $userIds, $reason): int {
            $release = app(UserDeletionContactRelease::class);
            $snapshot = $release->lockOwnership($userIds);
            $actor = User::query()->whereKey($actor->id)->lockForUpdate()->first();
            $this->assertSuperadmin($actor);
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

            app(UserDeletionObligationGuard::class)->assertMayDelete($userIds);
            $release->releaseLocked($userIds, $snapshot);
            app(\App\Modules\Identity\Application\Services\UserSocialDeletionBoundary::class)
                ->suppressLocked($users->modelKeys(), $actor);

            $users->each(function (User $user) use ($actor, $reason): void {
                // Administrative deletion never grants self-service restoration.
                $user->forceFill(['self_deleted_at' => null, 'remember_token' => null])->save();
                $user->tokens()->delete();
                $user->delete();
                $this->audit($actor, $user, 'admin_user_soft_deleted', $reason);
            });

            return $users->count();
        }, 3);
    }

    /** @param array<int> $userIds */
    public function restore(?User $actor, array $userIds, ?string $reason = null): int
    {
        $actor = $actor?->canonical()?->fresh();
        $this->assertSuperadmin($actor);
        $reason = $this->reason($reason);

        return DB::transaction(function () use ($actor, $userIds, $reason): int {
            $actor = User::query()->whereKey($actor->id)->lockForUpdate()->first();
            $this->assertSuperadmin($actor);
            $users = User::query()->onlyTrashed()->whereKey($userIds)->orderBy('id')->lockForUpdate()->get();
            if ($users->count() !== count(array_unique(array_map('intval', $userIds)))) {
                throw new UserCannotBeChangedException('Один из выбранных аккаунтов не найден.');
            }

            foreach ($users as $user) {
                if ($user->isAnonymized() || (int) $actor->id === (int) $user->id
                    || in_array($user->system_role, [UserSystemRoleEnum::SUPERADMIN, UserSystemRoleEnum::SYSTEM], true)
                    || $user->canonical_user_id !== null || $user->aliases()->withTrashed()->exists()) {
                    throw new UserCannotBeChangedException('Восстановление этого аккаунта недоступно.');
                }
            }

            // Legacy deleted accounts may predate social suppression.
            app(\App\Modules\Identity\Application\Services\UserSocialDeletionBoundary::class)
                ->suppressLocked($users->modelKeys(), $actor);
            $users->each(function (User $user) use ($actor, $reason): void {
                $user->forceFill([
                    'self_deleted_at' => null,
                    'status' => $user->isBlocked() ? UserStatusEnum::BLOCKED : UserStatusEnum::UNCONFIRMED,
                ]);
                $user->restore();
                $this->audit($actor, $user, 'admin_user_restored', $reason);
            });

            return $users->count();
        }, 3);
    }

    private function reason(?string $reason): string
    {
        if ($reason === null) {
            return 'Административная операция через существующий интерфейс.';
        }

        $reason = trim($reason);
        if (mb_strlen($reason) < 10 || mb_strlen($reason) > 500) {
            throw new UserCannotBeChangedException('Укажите основание от 10 до 500 символов.');
        }

        return $reason;
    }

    private function audit(User $actor, User $target, string $event, string $reason): void
    {
        AuditLog::query()->create([
            'actor_id' => app(CurrentActorResolver::class)->resolve($actor, null)?->id,
            'auditable_type' => User::class,
            'auditable_id' => $target->id,
            'event' => $event,
            'old_values' => [],
            'new_values' => [],
            'metadata' => ['reason' => $reason, 'actor_user_id' => $actor->id],
        ]);
    }

    private function assertSuperadmin(?User $actor): void
    {
        if (! $actor?->isConfirmed() || $actor->trashed() || $actor->isBlocked()
            || ! $actor->hasSystemRole(UserSystemRoleEnum::SUPERADMIN)) {
            throw new UserCannotBeChangedException('Доступ запрещен.');
        }
    }
}
