<?php

namespace App\Modules\Identity\Application\UseCases;

use App\Modules\Audit\Domain\Models\AuditLog;
use App\Modules\Identity\Application\Services\CurrentActorResolver;
use App\Modules\Identity\Application\Services\UserDeletionContactRelease;
use App\Modules\Identity\Application\Services\UserAnonymization;
use App\Modules\Identity\Application\Services\UserDeletionObligationGuard;
use App\Modules\Identity\Domain\Enums\UserSystemRoleEnum;
use App\Modules\Identity\Domain\Exceptions\UserCannotBeChangedException;
use App\Modules\Identity\Domain\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

/** Legacy class name retained while the irreversible anonymization contract replaces hard deletion. */
final class AdminForceDeleteUserHandler
{
    public function handle(?User $actor, int $userId, string $login, string $password, string $reason): void
    {
        $actor = $actor?->canonical()->fresh();
        $this->assertSuperadmin($actor);
        $reason = trim($reason);
        if (mb_strlen($reason) < 10 || mb_strlen($reason) > 500) {
            throw new UserCannotBeChangedException('Укажите основание от 10 до 500 символов.');
        }

        $rateKey = 'admin-user-force-delete:'.$actor->id;
        if (RateLimiter::tooManyAttempts($rateKey, 5)) {
            throw new UserCannotBeChangedException('Слишком много попыток подтверждения. Повторите позднее.');
        }

        $validPassword = User::query()->whereKey($actor->identityIds())->get()
            ->contains(fn (User $identity): bool => $identity->password !== null
                && ! $identity->isBlocked() && Hash::check($password, $identity->password));
        if (! $validPassword) {
            RateLimiter::hit($rateKey, 60);
            throw new UserCannotBeChangedException('Текущий пароль суперадминистратора неверен.');
        }
        RateLimiter::clear($rateKey);

        DB::transaction(function () use ($actor, $userId, $login, $reason): void {
            $release = app(UserDeletionContactRelease::class);
            $snapshot = $release->lockOwnership([$userId]);

            $actor = User::query()->whereKey($actor->id)->lockForUpdate()->first();
            $this->assertSuperadmin($actor);
            $target = User::withTrashed()->whereKey($userId)->lockForUpdate()->first();
            if ($target === null || ! $target->trashed() || $target->isAnonymized()
                || (int) $actor->id === $userId || $target->canonical_user_id !== null
                || $target->aliases()->withTrashed()->exists()
                || in_array($target->system_role, [UserSystemRoleEnum::SUPERADMIN, UserSystemRoleEnum::SYSTEM], true)) {
                throw new UserCannotBeChangedException('Окончательное удаление этого аккаунта недоступно.');
            }
            $confirmation = filled($target->username) ? $target->username : 'ID '.$target->id;
            if (strcasecmp(trim($login), $confirmation) !== 0) {
                throw new UserCannotBeChangedException('Введите указанный логин или ID удаляемого пользователя.');
            }

            // Historical business relations are retained, not recursively deleted.
            app(UserDeletionObligationGuard::class)->assertMayDelete([$userId]);
            $anonymization = app(UserAnonymization::class);
            $anonymization->assertPrepared($target);
            $release->releaseLocked([$userId], $snapshot);
            app(\App\Modules\Identity\Application\Services\UserSocialDeletionBoundary::class)
                ->suppressLocked([$userId], $actor);
            $anonymization->scrubLocked($target);

            AuditLog::query()->create([
                'actor_id' => app(CurrentActorResolver::class)->resolve($actor, null)?->id,
                'auditable_type' => User::class,
                'auditable_id' => $userId,
                'event' => 'admin_user_anonymized',
                'old_values' => [],
                'new_values' => [],
                'metadata' => ['actor_user_id' => $actor->id, 'reason' => $reason],
            ]);
        }, 3);
    }

    private function assertSuperadmin(?User $actor): void
    {
        if (! $actor?->isConfirmed() || $actor->trashed() || $actor->isBlocked()
            || ! $actor->hasSystemRole(UserSystemRoleEnum::SUPERADMIN)) {
            throw new UserCannotBeChangedException('Доступ запрещён.');
        }
    }
}
