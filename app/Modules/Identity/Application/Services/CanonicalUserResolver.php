<?php

namespace App\Modules\Identity\Application\Services;

use App\Modules\Identity\Domain\Models\User;

final class CanonicalUserResolver
{
    public function resolve(User $user): User
    {
        $physical = User::query()->find($user->id);
        if (! $physical || $physical->isIdentityAuthenticationRevoked()) {
            throw new \InvalidArgumentException('Войдите в основной аккаунт. Прежний способ входа отключён.');
        }
        $canonical = $physical->canonical();
        if (! User::query()->whereKey($physical->id)->whereNull('identity_authentication_revoked_at')->exists()
            || $canonical->isIdentityAuthenticationRevoked()) {
            throw new \InvalidArgumentException('Аккаунты были изменены. Повторите вход.');
        }

        return $canonical;
    }
}
