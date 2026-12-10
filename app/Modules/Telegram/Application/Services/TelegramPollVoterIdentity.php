<?php

namespace App\Modules\Telegram\Application\Services;

use App\Modules\Identity\Domain\Models\User;
use App\Modules\Telegram\Domain\Models\TelegramAccount;

/**
 * Read-only resolution of an existing Telegram link.
 *
 * A poll is not authentication or proof of consent. Do not call the account
 * creation/profile synchronization handler from a receipt or this projection.
 */
final class TelegramPollVoterIdentity
{
    /** @return array{state: 'linked'|'unlinked'|'excluded', user: ?User} */
    public function resolve(?TelegramAccount $account): array
    {
        if ($account === null) {
            return ['state' => 'unlinked', 'user' => null];
        }

        $source = $account->user;
        if ($source === null || $source->trashed() || $source->isAnonymized() || $source->isBlocked() || $source->isIdentityAuthenticationRevoked()) {
            return ['state' => 'excluded', 'user' => null];
        }

        $canonical = $source->canonical();
        // canonical() can stop at an unavailable parent or a broken cycle.
        if ($canonical->canonical_user_id !== null || $canonical->trashed()
            || $canonical->isAnonymized() || $canonical->isBlocked()) {
            return ['state' => 'excluded', 'user' => null];
        }

        return ['state' => 'linked', 'user' => $canonical];
    }
}
