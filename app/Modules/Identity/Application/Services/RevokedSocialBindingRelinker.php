<?php

namespace App\Modules\Identity\Application\Services;

use App\Modules\Identity\Domain\Enums\UserSystemRoleEnum;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Telegram\Domain\Models\TelegramAccount;
use App\Modules\Vk\Domain\Models\VkAccount;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

final class RevokedSocialBindingRelinker
{
    /**
     * A new, server-issued link flow must postdate the revocation.
     * Moving one verified binding must not reactivate the source identity.
     * The caller already holds the provider's identity lock and binding row.
     */
    public function reattachLocked(User $actor, User $owner, TelegramAccount|VkAccount $binding, ?int $flowIssuedAt): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Social re-link requires a transaction.');
        }

        $ids = [(int) $actor->id, (int) $owner->id];
        $users = User::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $primary = $users->get($actor->id);
        $source = $users->get($owner->id);
        if (! $primary || ! $source || $primary->canonical_user_id !== null
            || $primary->isIdentityAuthenticationRevoked() || $primary->isBlocked() || $primary->isAnonymized()
            || $source->isBlocked() || $source->isAnonymized()
            || ! $source->isIdentityAuthenticationRevoked()
            || (int) $source->canonical_user_id !== (int) $primary->id
            || (int) $binding->user_id !== (int) $source->id
            || $flowIssuedAt === null || $flowIssuedAt <= $source->identity_authentication_revoked_at->timestamp) {
            throw new InvalidArgumentException('Начните новую привязку из основного аккаунта.');
        }
        // Privileged destinations require their own step-up authorization.
        // Leave these disabled until the dedicated privileged flow is ready.
        if ($primary->system_role !== UserSystemRoleEnum::USER) {
            throw new InvalidArgumentException('Повторная привязка для аккаунта с расширенными правами требует отдельного подтверждения.');
        }

        $binding->forceFill(['user_id' => $primary->id])->save();
    }
}
