<?php

namespace App\Modules\Ai\Infrastructure\Gateways;

use App\Modules\Ai\Application\Contracts\AsynchronousPlayerCharacterAiGateway;
use App\Modules\Ai\Application\Dto\GeneratedPlayerCharacterImage;
use App\Modules\Ai\Application\Services\PlayerCharacterGenerationBilling;
use App\Modules\Ai\Domain\Enums\PlayerCharacterGenerationStatusEnum;
use App\Modules\Ai\Domain\Exceptions\AiServiceException;
use App\Modules\Ai\Domain\Models\PlayerCharacterGeneration;
use App\Modules\Identity\Domain\Models\User;
use Illuminate\Support\Facades\DB;
use Throwable;

final readonly class BillableGitHubOpenAiPlayerCharacterAiGateway implements AsynchronousPlayerCharacterAiGateway
{
    public function __construct(
        private GitHubOpenAiPlayerCharacterAiGateway $gateway,
        private PlayerCharacterGenerationBilling $billing,
    ) {}

    public function validateFaceReferences(array $references): array
    {
        return $this->gateway->validateFaceReferences($references);
    }

    public function generatePlayerCharacter(array $payload): GeneratedPlayerCharacterImage
    {
        $generationId = trim((string) ($payload['generation_id'] ?? ''));
        $canonicalOwnerId = (int) ($payload['user_id'] ?? 0);

        $generation = $generationId === ''
            ? null
            : PlayerCharacterGeneration::query()->where('public_id', $generationId)->first();

        if ($generation === null || $canonicalOwnerId < 1) {
            throw AiServiceException::generationFailed();
        }

        $olderActiveGenerationExists = PlayerCharacterGeneration::query()
            ->where('user_id', $generation->user_id)
            ->where('id', '<', $generation->id)
            ->whereIn('status', [
                PlayerCharacterGenerationStatusEnum::PENDING->value,
                PlayerCharacterGenerationStatusEnum::PROCESSING->value,
            ])
            ->where(function ($query): void {
                $query->whereNull('expires_at')->orWhere('expires_at', '>', now());
            })
            ->exists();

        if ($olderActiveGenerationExists) {
            PlayerCharacterGeneration::query()->whereKey($generation->id)
                ->whereIn('status', ['pending', 'processing'])->update([
                'status' => PlayerCharacterGenerationStatusEnum::FAILED->value,
                'error_code' => 'generation_in_progress',
                'error_message' => 'Другая генерация модели уже выполняется.',
                'failed_at' => now(),
            ]);

            throw new AiServiceException(
                'generation_in_progress',
                'Другая генерация модели уже выполняется.',
                409,
            );
        }

        try {
            DB::transaction(function () use ($generation, $canonicalOwnerId): void {
                User::query()->whereKey($generation->user_id)->lockForUpdate()->firstOrFail();
                $current = PlayerCharacterGeneration::query()->whereKey($generation->id)->lockForUpdate()->firstOrFail();
                if ($current->status->isTerminal()) {
                    throw AiServiceException::generationFailed();
                }
                $this->billing->charge($current, $canonicalOwnerId);
            });

            return $this->gateway->generatePlayerCharacter($payload);
        } catch (Throwable $exception) {
            // A failed charge or dispatch may not leave a pending request or
            // consume credits. Refund is idempotent and uses the exact split.
            $this->billing->refund($generation);
            throw $exception;
        }
    }
}
