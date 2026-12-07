<?php

namespace App\Modules\Identity\Application\UseCases;

use App\Modules\Identity\Application\Services\UserDeletionContactRelease;
use App\Modules\Identity\Application\Services\UserDeletionObligationGuard;
use App\Modules\Identity\Domain\Enums\AccountDeletionBlockReason;
use App\Modules\Identity\Domain\Exceptions\UserCannotBeChangedException;
use App\Modules\Identity\Domain\Models\User;
use Illuminate\Support\Facades\DB;

final class DeleteOwnAccountHandler
{
    public function handle(User $user): void
    {
        $canonical = $user->canonical();
        $identityIds = $canonical->identityIds();
        $canonicalId = (int) $canonical->id;

        DB::transaction(function () use ($identityIds, $canonicalId, $user): void {
            $release = app(UserDeletionContactRelease::class);
            $snapshot = $release->lockOwnership($identityIds);
            $users = User::query()
                ->whereKey($identityIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $lockedCanonical = $users->firstWhere('id', $canonicalId);
            if ($lockedCanonical === null
                || $lockedCanonical->canonical_user_id !== null
                || $lockedCanonical->identityIds() !== $identityIds
                || ! $users->contains('id', $user->id)
                || $users->count() !== count($identityIds)) {
                throw new UserCannotBeChangedException('Аккаунт изменился. Повторите удаление.', 409, AccountDeletionBlockReason::ACCOUNT_CHANGED);
            }

            app(UserDeletionObligationGuard::class)->assertMayDelete($identityIds);
            $release->releaseLocked($identityIds, $snapshot);
            app(\App\Modules\Identity\Application\Services\UserSocialDeletionBoundary::class)
                ->suppressLocked([$canonicalId], $lockedCanonical);

            $users->each(function (User $account) use ($canonicalId): void {
                // Preserve origin of the deletion, not a public restoration right.
                $account->forceFill(['remember_token' => null]);
                if ((int) $account->id === $canonicalId) {
                    $account->forceFill(['self_deleted_at' => now()]);
                }
                $account->save();
                $account->tokens()->delete();
                $account->delete();
            });
        }, 3);
    }
}
