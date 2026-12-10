<?php

namespace App\Modules\Vk\Application\UseCases;

use App\Modules\Contact\Application\UseCases\SyncVerifiedVkContactHandler;
use App\Modules\Identity\Application\DTO\PrivacyConsentDTO;
use App\Modules\Identity\Application\Services\UsernameSuggestionService;
use App\Modules\Identity\Domain\Enums\UserRegistrationChannelEnum;
use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Enums\UserSystemRoleEnum;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Identity\Domain\Models\UserConsent;
use App\Modules\Vk\Application\DTO\VkUserIdentityDTO;
use App\Modules\Vk\Domain\Models\VkAccount;
use App\Modules\Vk\Infrastructure\Jobs\SyncVkProfileAvatarJob;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class ResolveVkUserHandler
{
    public function __construct(
        private readonly SyncVerifiedVkContactHandler $syncVerifiedVkContact,
        private readonly SyncVkProfileDataHandler $syncProfileData,
    ) {}

    /** @return array{user: User, vk_account: VkAccount, created: bool} */
    public function handle(VkUserIdentityDTO $identity, ?PrivacyConsentDTO $privacyConsent = null): array
    {
        return Cache::lock("vk:user:{$identity->id}", 15)->block(5, function () use ($identity, $privacyConsent): array {
            $result = DB::transaction(fn (): array => $this->resolve($identity, $privacyConsent));
            $canonicalUser = $result['user']->canonical();

            if (! $canonicalUser->isBlocked()) {
                $this->syncVerifiedVkContact->handle($canonicalUser, $identity, 'vk_id_auth');
                SyncVkProfileAvatarJob::dispatch($result['vk_account']->id)->afterResponse();
            }

            return $result;
        });
    }

    /** @return array{user: User, vk_account: VkAccount, created: bool} */
    private function resolve(VkUserIdentityDTO $identity, ?PrivacyConsentDTO $privacyConsent): array
    {
        $account = VkAccount::query()->where('vk_user_id', $identity->id)->lockForUpdate()->first();
        $created = false;

        if ($account === null) {
            if ($privacyConsent === null) {
                throw new \InvalidArgumentException('Для создания аккаунта через VK ID требуется отдельное согласие на обработку персональных данных.');
            }

            $user = User::query()->create([
                'username' => $this->uniqueUsername($identity->id),
                'password' => null,
                'password_updated_at' => null,
                'is_temporary_password' => false,
                'registration_channel' => UserRegistrationChannelEnum::VK_ID,
                'system_role' => UserSystemRoleEnum::USER,
                'status' => UserStatusEnum::UNCONFIRMED,
                'personal_data_distribution_required_at' => now(),
            ]);
            $user->createProfile([]);
            $user->consents()->create([
                'type' => UserConsent::TYPE_PERSONAL_DATA_PROCESSING,
                'document_version' => $privacyConsent->documentVersion,
                'accepted_at' => $privacyConsent->acceptedAt,
                'source' => $privacyConsent->source,
                'ip_address' => $privacyConsent->ipAddress,
                'user_agent' => $privacyConsent->userAgent,
            ]);
            $account = new VkAccount(['vk_user_id' => $identity->id]);
            $account->user()->associate($user);
            $created = true;
        } else {
            $user = $account->user()->lockForUpdate()->firstOrFail();
        }

        if ($user->isIdentityAuthenticationRevoked()) {
            throw new \InvalidArgumentException('Войдите в основной аккаунт. Прежняя привязка требует подтверждения.');
        }

        $account->forceFill([
            'first_name' => $identity->firstName,
            'last_name' => $identity->lastName,
            'avatar_url' => $identity->avatarUrl ?: $account->avatar_url,
            'last_auth_at' => now(),
            'raw_data' => $identity->rawData,
        ])->save();

        if (! $user->canonical()->isBlocked()) {
            $this->syncProfileData->handle($user, $identity);
        }

        return [
            'user' => $user->loadMissing('profile'),
            'vk_account' => $account->refresh(),
            'created' => $created,
        ];
    }

    private function uniqueUsername(string $vkUserId): string
    {
        $safeId = Str::lower(preg_replace('/[^0-9A-Za-z_-]/', '', $vkUserId) ?: 'user');
        $base = "vk_{$safeId}";
        $usernames = app(UsernameSuggestionService::class);
        $base = rtrim(substr($base, 0, 25), '._-');

        if ($usernames->isAvailable($base)) {
            return $base;
        }

        do {
            $username = $base.'_'.Str::lower(Str::random(6));
        } while (! $usernames->isAvailable($username));

        return $username;
    }
}
