<?php

namespace App\Modules\Finance\Application\Services;

use App\Modules\Finance\Domain\Enums\WalletOperationStatusEnum;
use App\Modules\Finance\Domain\Enums\WalletOperationTypeEnum;
use App\Modules\Finance\Domain\Enums\WalletOwnerTypeEnum;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Finance\Domain\Exceptions\WalletException;
use App\Modules\Finance\Domain\Exceptions\WalletIdempotencyException;
use App\Modules\Finance\Domain\Models\Wallet;
use App\Modules\Finance\Domain\Models\WalletOperation;
use BackedEnum;
use Closure;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;

final class IdempotentWalletMutation
{
    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $metadata
     * @param Closure(Wallet, WalletOperation): void $callback
     */
    public function execute(
        Wallet $wallet,
        WalletOperationTypeEnum $operationType,
        string $idempotencyKey,
        array $payload,
        Closure $callback,
        ?int $performedByUserId = null,
        ?string $referenceType = null,
        ?string $referenceKey = null,
        array $metadata = [],
    ): WalletOperation {
        if ($idempotencyKey === '' || strlen($idempotencyKey) > 64) {
            throw new WalletException('Ключ идемпотентности финансовой операции должен содержать от 1 до 64 символов.');
        }

        if ($referenceType !== null && strlen($referenceType) > 80) {
            throw new WalletException('Тип ссылки финансовой операции не должен превышать 80 символов.');
        }

        if ($referenceKey !== null && strlen($referenceKey) > 191) {
            throw new WalletException('Ключ ссылки финансовой операции не должен превышать 191 символ.');
        }

        $metadata = $this->canonicalize($metadata);
        $requestHash = hash('sha256', json_encode($this->canonicalize([
            'wallet_id' => (int) $wallet->id,
            'operation_type' => $operationType,
            'performed_by_user_id' => $performedByUserId,
            'reference_type' => $referenceType,
            'reference_key' => $referenceKey,
            'payload' => $payload,
            'metadata' => $metadata,
        ]), JSON_THROW_ON_ERROR));

        return DB::transaction(function () use (
            $wallet,
            $operationType,
            $idempotencyKey,
            $requestHash,
            $payload,
            $callback,
            $performedByUserId,
            $referenceType,
            $referenceKey,
            $metadata,
        ): WalletOperation {
            // Account anonymization and every ordinary ledger mutation share
            // the owner lock, taken before the wallet. Soft deletion alone
            // still permits settlement of outstanding financial obligations.
            $owner = $wallet->owner_type === WalletOwnerTypeEnum::USER
                ? User::withTrashed()->whereKey($wallet->owner_id)->lockForUpdate()->first()
                : null;
            if ($wallet->owner_type === WalletOwnerTypeEnum::USER && $owner === null) {
                throw new WalletException('Владелец кошелька недоступен.');
            }
            $lockedWallet = Wallet::query()->whereKey($wallet->id)->lockForUpdate()->firstOrFail();
            if ($lockedWallet->owner_type !== $wallet->owner_type
                || (int) $lockedWallet->owner_id !== (int) $wallet->owner_id) {
                throw new WalletException('Владелец кошелька изменился.');
            }

            $now = now();

            WalletOperation::query()->insertOrIgnore([
                'type' => $operationType->value,
                'idempotency_key' => $idempotencyKey,
                'request_hash' => $requestHash,
                'performed_by_user_id' => $performedByUserId,
                'reference_type' => $referenceType,
                'reference_key' => $referenceKey,
                'metadata' => $metadata === [] ? null : json_encode($metadata, JSON_THROW_ON_ERROR),
                'status' => WalletOperationStatusEnum::PROCESSING->value,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $operation = WalletOperation::query()
                ->where('idempotency_key', $idempotencyKey)
                ->lockForUpdate()
                ->firstOrFail();

            if ($operation->type !== $operationType || $operation->request_hash !== $requestHash) {
                throw new WalletIdempotencyException;
            }

            if ($operation->status === WalletOperationStatusEnum::COMPLETED) {
                return $operation->load('entries');
            }

            if ($operation->status !== WalletOperationStatusEnum::PROCESSING) {
                throw new WalletException('Финансовая операция временно недоступна.');
            }

            if ($owner?->isAnonymized()) {
                throw new WalletException('Финансовая операция для обезличенного аккаунта недоступна.');
            }

            $callback($lockedWallet, $operation);

            $operation->forceFill([
                'status' => WalletOperationStatusEnum::COMPLETED,
                'completed_at' => now(),
            ])->save();

            return $operation->fresh('entries');
        });
    }

    private function canonicalize(mixed $value): mixed
    {
        if ($value instanceof BackedEnum) {
            return $value->value;
        }

        if ($value instanceof DateTimeInterface) {
            return $value->format(DATE_ATOM);
        }

        if (! is_array($value)) {
            return $value;
        }

        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(fn (mixed $item): mixed => $this->canonicalize($item), $value);
    }
}
