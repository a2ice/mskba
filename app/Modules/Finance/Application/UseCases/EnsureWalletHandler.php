<?php

namespace App\Modules\Finance\Application\UseCases;

use App\Modules\Finance\Application\Services\WalletOwnerResolver;
use App\Modules\Finance\Domain\Enums\WalletOwnerTypeEnum;
use App\Modules\Finance\Domain\Enums\WalletTypeEnum;
use App\Modules\Finance\Domain\Models\Wallet;
use App\Modules\Finance\Domain\Exceptions\WalletException;
use App\Modules\Identity\Domain\Models\User;
use Illuminate\Support\Facades\DB;

final readonly class EnsureWalletHandler
{
    public function __construct(private WalletOwnerResolver $owners) {}

    public function handle(
        WalletOwnerTypeEnum $ownerType,
        int $ownerId,
        WalletTypeEnum $walletType = WalletTypeEnum::MAIN,
        string $currency = 'RUB',
    ): Wallet {
        $canonicalOwnerId = $this->owners->canonicalOwnerId($ownerType, $ownerId);
        $currency = strtoupper(trim($currency));

        if ($currency !== 'RUB') {
            throw new \InvalidArgumentException('В первой версии Finance поддерживает только RUB.');
        }

        return DB::transaction(function () use ($ownerType, $canonicalOwnerId, $walletType, $currency): Wallet {
            if ($ownerType === WalletOwnerTypeEnum::USER) {
                $owner = User::query()->whereKey($canonicalOwnerId)->lockForUpdate()->first();
                if ($owner === null || $owner->canonical_user_id !== null || $owner->isAnonymized()) {
                    throw new WalletException('Владелец кошелька недоступен.');
                }
            }
            return Wallet::query()->firstOrCreate([
                'owner_type' => $ownerType->value,
                'owner_id' => $canonicalOwnerId,
                'type' => $walletType->value,
                'currency' => $currency,
            ]);
        });
    }
}
