<?php

namespace App\Modules\Identity\Application\Services;

use App\Modules\Contact\Domain\Models\Contact;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Telegram\Domain\Models\TelegramAccount;
use App\Modules\Vk\Domain\Models\VkAccount;
use InvalidArgumentException;

final class UserIdentityMergeAccessPolicy
{
    /** A retained, existing login route; not a claim that delivery is currently online. */
    public function hasLogin(User $user): bool
    {
        $trusted = User::query()->whereIn('id', $user->identityIds())
            ->whereNull('identity_authentication_revoked_at')->get();

        $hasIdentifier = $trusted->contains(fn (User $member): bool => filled($member->username))
            || $user->identityContactsQuery()->whereIn('contactable_id', $trusted->pluck('id'))
                ->whereIn('type', ['email', 'phone', 'telegram'])->whereNotNull('verified_at')->exists();

        return ($hasIdentifier && $trusted->contains(fn (User $member): bool => filled($member->password)))
            || TelegramAccount::query()->whereIn('user_id', $trusted->pluck('id'))->exists()
            || VkAccount::query()->whereIn('user_id', $trusted->pluck('id'))->exists();
    }

    public function assertRetainedAccess(User $primary, User $source, bool $selfService): void
    {
        // Blocked identities must remain blocked. Administrative resolution
        // of two records without credentials does not remove a login route.
        if ($primary->isBlocked()) {
            return;
        }
        $ids = [...$primary->identityIds(), ...$source->identityIds()];
        $inherited = TelegramAccount::query()->whereIn('user_id', $ids)->exists()
            || VkAccount::query()->whereIn('user_id', $ids)->exists()
            || Contact::query()->where('contactable_type', 'user')
                ->whereIn('contactable_id', $ids)->where('type', 'email')->whereNotNull('verified_at')->exists();
        if (! $this->hasLogin($primary) && ! $inherited && ($selfService || $this->hasLogin($source))) {
            throw new InvalidArgumentException('У основного аккаунта нет сохранённого способа входа. Сначала настройте вход в основной аккаунт.');
        }
    }
}
