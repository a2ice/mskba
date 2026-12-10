<?php

namespace App\Modules\Identity\Application\Services;

use App\Modules\Identity\Domain\Models\User;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Called under the merge's user-row locks, before the canonical link changes.
 * Keep historical business identities distinct from authentication authority.
 */
final class UserIdentityMergeAccessRevoker
{
    /** @param list<int> $sourceIds */
    public function revokeLocked(array $sourceIds): void
    {
        if (DB::transactionLevel() === 0 || $sourceIds === []) {
            throw new LogicException('Identity access revocation requires a locked merge transaction.');
        }

        $users = User::withTrashed()->whereIn('id', $sourceIds)->orderBy('id')->lockForUpdate()->get();
        if ($users->count() !== count(array_unique($sourceIds))) {
            throw new LogicException('Identity membership changed during access revocation.');
        }

        $now = now();
        foreach ($users as $user) {
            $user->forceFill([
                'identity_authentication_revoked_at' => $now,
                'password' => null,
                'password_updated_at' => $now,
                'is_temporary_password' => false,
                'remember_token' => null,
            ])->save();
            $user->tokens()->delete();
        }

        if (config('session.driver') === 'database') {
            DB::connection(config('session.connection'))
                ->table(config('session.table', 'sessions'))
                ->whereIn('user_id', $sourceIds)->delete();
        }
    }
}
