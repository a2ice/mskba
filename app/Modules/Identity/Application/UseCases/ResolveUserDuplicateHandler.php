<?php

namespace App\Modules\Identity\Application\UseCases;

use App\Modules\Identity\Application\Services\UserDuplicateSelfServiceProofStore;
use App\Modules\Identity\Application\Services\UserDuplicateVerificationConversation;
use App\Modules\Identity\Application\Services\UserIdentityMergeAccessPolicy;
use App\Modules\Identity\Application\Services\UserIdentityMergeAccessRevoker;
use App\Modules\Identity\Application\Services\UserIdentityMergeContacts;
use App\Modules\Identity\Domain\Enums\UserDuplicateStatusEnum;
use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Enums\UserSystemRoleEnum;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Identity\Domain\Models\UserDuplicate;
use App\Modules\Notification\Application\Services\IdentityMergeNotifications;
use App\Modules\Reaction\Application\Services\CanonicalReactionConsolidator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use InvalidArgumentException;

final class ResolveUserDuplicateHandler
{
    public function __construct(
        private readonly UserDuplicateSelfServiceProofStore $selfServiceProofs,
        private readonly CanonicalReactionConsolidator $reactionConsolidator,
        private readonly UserIdentityMergeAccessRevoker $accessRevoker,
        private readonly UserIdentityMergeAccessPolicy $accessPolicy,
        private readonly UserIdentityMergeContacts $mergeContacts,
        private readonly IdentityMergeNotifications $mergeNotifications,
    ) {}

    public function reject(UserDuplicate $candidate, ?User $resolvedBy, ?string $reason = null): void
    {
        DB::transaction(function () use ($candidate, $resolvedBy, $reason): void {
            $candidate = UserDuplicate::query()->whereKey($candidate->id)->lockForUpdate()->firstOrFail();
            $this->assertAdminResolutionAllowed($resolvedBy);

            if ($candidate->status === UserDuplicateStatusEnum::MERGED) {
                throw new InvalidArgumentException('Уже объединённую пару нельзя отклонить.');
            }

            $candidate->forceFill([
                'status' => UserDuplicateStatusEnum::REJECTED,
                'resolved_evidence_hash' => $candidate->evidence_hash,
                'resolved_by' => $resolvedBy?->canonical()->id,
                'resolved_at' => now(),
                'metadata' => array_replace($candidate->metadata ?? [], [
                    'resolution' => 'rejected',
                    'resolution_reason' => $reason,
                ]),
            ])->save();
            app(UserDuplicateVerificationConversation::class)->closeForDecision($candidate);
        });
    }

    public function merge(
        UserDuplicate $candidate,
        int $canonicalUserId,
        ?User $resolvedBy,
        bool $selfService = false,
        ?string $selfServiceSessionId = null,
        ?bool $privilegedConfirmed = null,
        #[\SensitiveParameter] ?string $currentPassword = null,
    ): User {
        return DB::transaction(function () use (
            $candidate,
            $canonicalUserId,
            $resolvedBy,
            $selfService,
            $selfServiceSessionId,
            $privilegedConfirmed,
            $currentPassword,
        ): User {
            $candidate = UserDuplicate::query()
                ->whereKey($candidate->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $selfService) {
                $this->assertAdminResolutionAllowed($resolvedBy);
            }

            if ($candidate->status !== UserDuplicateStatusEnum::PENDING) {
                throw new InvalidArgumentException('Объединить можно только активного кандидата на дублирование.');
            }

            if (! $candidate->evidence()->where('is_active', true)->exists()) {
                throw new InvalidArgumentException('У пары больше нет актуальных подтверждений дублирования.');
            }

            $pairIds = [(int) $candidate->user_id, (int) $candidate->duplicate_user_id];

            if (! in_array($canonicalUserId, $pairIds, true)) {
                throw new InvalidArgumentException('Канонический пользователь должен входить в пару кандидата.');
            }

            $pairUsers = User::withTrashed()->whereIn('id', $pairIds)->get();
            if ($pairUsers->count() !== 2) {
                throw new InvalidArgumentException('Один из пользователей кандидата не найден.');
            }
            $identityRootIds = $pairUsers
                ->map(fn (User $user): int => (int) $user->canonical()->id)
                ->unique()
                ->values();
            $identityUsers = User::withTrashed()
                ->where(function ($query) use ($identityRootIds): void {
                    $query
                        ->whereIn('id', $identityRootIds)
                        ->orWhereIn('canonical_user_id', $identityRootIds);
                })
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            /** @var User $requestedCanonical */
            $requestedCanonical = $identityUsers->get($canonicalUserId);
            /** @var User $other */
            $other = $identityUsers->get($pairIds[0] === $canonicalUserId ? $pairIds[1] : $pairIds[0]);

            if ($requestedCanonical === null || $other === null) {
                throw new InvalidArgumentException('Пара кандидата изменилась. Запустите проверку дублей повторно.');
            }

            if ($requestedCanonical->trashed() || $other->trashed()) {
                throw new InvalidArgumentException('Удалённые аккаунты нельзя объединять через механизм дублей.');
            }

            $canonical = $requestedCanonical->canonical();
            $sourceCanonical = $other->canonical();

            $currentRootIds = collect([$canonical->id, $sourceCanonical->id])->sort()->values();
            if ($currentRootIds->all() !== $identityRootIds->sort()->values()->all()) {
                throw new InvalidArgumentException('Пара кандидата была изменена параллельным объединением. Повторите операцию.');
            }

            if ($canonical->id === $sourceCanonical->id) {
                throw new InvalidArgumentException('Эти аккаунты уже относятся к одной identity.');
            }

            if ($canonical->system_role === UserSystemRoleEnum::SUPERADMIN
                && ($requestedCanonical->id !== $canonical->id || $other->id !== $sourceCanonical->id)) {
                throw new InvalidArgumentException('Защищённое присоединение требует двух основных записей.');
            }
            $this->assertRoleMergeAllowed($canonical, $sourceCanonical, $selfService, $resolvedBy, $privilegedConfirmed, $currentPassword);
            if ($canonical->isIdentityAuthenticationRevoked() || $sourceCanonical->isIdentityAuthenticationRevoked()
                || $canonical->isAnonymized() || $sourceCanonical->isAnonymized()) {
                throw new InvalidArgumentException('Аккаунт недоступен для объединения.');
            }
            // Administrative UI must recheck the separately confirmed risk
            // against the roles locked in this transaction, not stale form data.
            if (! $selfService && $privilegedConfirmed === false
                && ($canonical->system_role !== UserSystemRoleEnum::USER
                    || $sourceCanonical->system_role !== UserSystemRoleEnum::USER)) {
                throw new InvalidArgumentException('Отдельно подтвердите объединение аккаунта с расширенными правами.');
            }

            $this->assertStatusMergeAllowed($canonical, $sourceCanonical, $selfService);

            $this->accessPolicy->assertRetainedAccess($canonical, $sourceCanonical, $selfService);

            if ($selfService) {
                if (! $this->canSelfResolve($candidate, $resolvedBy)) {
                    throw new InvalidArgumentException('Недостаточно подтверждений для самостоятельного объединения аккаунтов.');
                }

                if (
                    $resolvedBy === null
                    || $selfServiceSessionId === null
                    || ! $this->selfServiceProofs->consume($candidate, $resolvedBy, $selfServiceSessionId)
                ) {
                    throw new InvalidArgumentException('Подтверждение Telegram устарело. Повторно подтвердите Telegram перед объединением аккаунтов.');
                }
            }

            $sourceIds = $sourceCanonical->identityIds();
            $lockedSourceIds = $identityUsers->filter(fn (User $user): bool => (int) $user->id === (int) $sourceCanonical->id
                || (int) $user->canonical_user_id === (int) $sourceCanonical->id)->keys()->map(fn ($id): int => (int) $id)->sort()->values()->all();
            if ($sourceIds !== $lockedSourceIds) {
                throw new InvalidArgumentException('Состав присоединяемого аккаунта изменился. Повторите операцию.');
            }
            $this->mergeContacts->combineLocked($canonical, $canonical->identityIds(), $sourceIds);
            $this->accessRevoker->revokeLocked($sourceIds);

            User::query()
                ->where('canonical_user_id', $sourceCanonical->id)
                ->update(['canonical_user_id' => $canonical->id]);

            $sourceCanonical->forceFill([
                'canonical_user_id' => $canonical->id,
            ])->save();

            $canonical->forceFill([
                'canonical_user_id' => null,
            ])->save();

            $this->reactionConsolidator->consolidate($canonical);

            $candidate->forceFill([
                'status' => UserDuplicateStatusEnum::MERGED,
                'resolved_evidence_hash' => $candidate->evidence_hash,
                'resolved_by' => $resolvedBy?->canonical()->id,
                'resolved_at' => now(),
                'metadata' => array_replace($candidate->metadata ?? [], [
                    'resolution' => $selfService ? 'self_service_merge' : 'admin_merge',
                    'own_password_confirmed' => $canonical->system_role === UserSystemRoleEnum::SUPERADMIN,
                    'canonical_user_id' => (int) $canonical->id,
                ]),
            ])->save();

            app(UserDuplicateVerificationConversation::class)->closeForDecision($candidate);

            $this->mergeNotifications->complete($canonical, $sourceCanonical, $sourceIds, $candidate);

            return $canonical->refresh();
        });
    }

    private function canSelfResolve(UserDuplicate $candidate, ?User $resolvedBy): bool
    {
        if ($resolvedBy === null) {
            return false;
        }

        $resolvedCanonicalId = (int) $resolvedBy->canonical()->id;
        $pairIds = [(int) $candidate->user_id, (int) $candidate->duplicate_user_id];

        if (! in_array($resolvedCanonicalId, $pairIds, true)) {
            return false;
        }

        return $candidate->evidence()
            ->where('is_active', true)
            ->where('type', 'telegram_identity')
            ->get()
            ->contains(function ($evidence) use ($resolvedCanonicalId): bool {
                return (int) ($evidence->metadata['self_service_user_id'] ?? 0) === $resolvedCanonicalId
                    && ($evidence->metadata['source'] ?? null) === 'signed_telegram_auth';
            });
    }

    private function assertAdminResolutionAllowed(?User $resolvedBy): void
    {
        $actor = $resolvedBy ? User::query()->find($resolvedBy->id) : null;

        if (
            $actor === null
            || $actor->trashed()
            || $actor->isAnonymized()
            || $actor->isIdentityAuthenticationRevoked()
            || $actor->canonical_user_id !== null
            || $actor->status !== UserStatusEnum::CONFIRMED
            || $actor->system_role !== UserSystemRoleEnum::SUPERADMIN
        ) {
            throw new InvalidArgumentException('Разрешать или отклонять дубли пользователей может только подтверждённый суперадминистратор.');
        }
    }

    private function assertRoleMergeAllowed(
        User $canonical,
        User $source,
        bool $selfService,
        ?User $actor,
        ?bool $privilegedConfirmed,
        #[\SensitiveParameter] ?string $currentPassword,
    ): void {
        if ($source->system_role === UserSystemRoleEnum::SUPERADMIN
            || $source->system_role === UserSystemRoleEnum::SYSTEM
            || $canonical->system_role === UserSystemRoleEnum::SYSTEM) {
            throw new InvalidArgumentException('Системный аккаунт и суперадминистратор не могут быть присоединяемыми аккаунтами. Системный аккаунт нельзя объединять.');
        }

        if ($canonical->system_role === UserSystemRoleEnum::SUPERADMIN) {
            if ($selfService || $actor === null || (int) $actor->id !== (int) $canonical->id
                || ! $canonical->isConfirmed() || $canonical->isBlocked() || $source->isBlocked()
                || $canonical->isIdentityAuthenticationRevoked() || $canonical->isAnonymized()
                || $canonical->canonical_user_id !== null || $privilegedConfirmed !== true) {
                throw new InvalidArgumentException('Присоединить аккаунт к суперадминистратору может только сам подтверждённый суперадминистратор.');
            }
            // Check the exact locked primary password, not any alias credential.
            // No reusable proof, password persistence or password in audit.
            $key = 'identity:privileged-merge:'.$canonical->id;
            if (RateLimiter::tooManyAttempts($key, 5)) {
                throw new InvalidArgumentException('Слишком много попыток. Повторите позже.');
            }
            if ($currentPassword === null || strlen($currentPassword) > 1024
                || ! $canonical->password || $canonical->is_temporary_password
                || ! Hash::check($currentPassword, $canonical->password)) {
                RateLimiter::hit($key, 600);
                throw new InvalidArgumentException('Подтвердите операцию собственным действующим паролем.');
            }

            return;
        }

        if ($selfService && ($canonical->system_role !== UserSystemRoleEnum::USER
                || $source->system_role !== UserSystemRoleEnum::USER)) {
            throw new InvalidArgumentException('Аккаунт с расширенными системными правами может объединить только суперадминистратор после ручной проверки.');
        }
    }

    private function assertStatusMergeAllowed(User $canonical, User $source, bool $selfService): void
    {
        $hasBlockedAccount = $canonical->status === UserStatusEnum::BLOCKED
            || $source->status === UserStatusEnum::BLOCKED;

        if (! $hasBlockedAccount) {
            return;
        }

        if ($selfService) {
            throw new InvalidArgumentException('Заблокированный аккаунт нельзя объединить самостоятельно. Обратитесь к администратору.');
        }

        if ($canonical->status !== UserStatusEnum::BLOCKED) {
            throw new InvalidArgumentException('При объединении с заблокированным аккаунтом заблокированный аккаунт должен остаться основным, чтобы не снять ограничение через merge.');
        }
    }
}
