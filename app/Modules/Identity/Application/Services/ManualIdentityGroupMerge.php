<?php

namespace App\Modules\Identity\Application\Services;

use App\Modules\Contact\Domain\Models\Contact;
use App\Modules\Identity\Application\UseCases\ResolveUserDuplicateHandler;
use App\Modules\Identity\Domain\Enums\UserDuplicateEvidenceTypeEnum;
use App\Modules\Identity\Domain\Enums\UserSystemRoleEnum as Role;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Identity\Domain\Models\UserDuplicate;
use App\Modules\Telegram\Domain\Models\TelegramAccount;
use App\Modules\Vk\Domain\Models\VkAccount;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class ManualIdentityGroupMerge
{
    public const MAX_USERS = 10;

    public function __construct(
        private readonly UserDuplicateDetector $detector,
        private readonly ResolveUserDuplicateHandler $merge,
        private readonly UserIdentityMergeContacts $contacts,
    ) {}

    public function normalizeIds(array $ids): array
    {
        $normalized = [];
        foreach ($ids as $id) {
            if (! is_scalar($id) || ! filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])) {
                throw new InvalidArgumentException('Некорректный выбор пользователей.');
            }
            $normalized[] = (int) $id;
        }
        if (count($normalized) !== count(array_unique($normalized)) || count($normalized) < 2 || count($normalized) > self::MAX_USERS) {
            throw new InvalidArgumentException('Выберите от 2 до '.self::MAX_USERS.' различных аккаунтов.');
        }
        sort($normalized, SORT_NUMERIC);

        return $normalized;
    }

    public function review(User $actor, array $ids, ?int $primaryId = null, bool $lock = false): array
    {
        $ids = $this->normalizeIds($ids);
        $actor = User::query()->find($actor->id);
        if (! $actor || ! $actor->isConfirmed() || $actor->system_role !== Role::SUPERADMIN
            || $actor->canonical_user_id !== null || $actor->isIdentityAuthenticationRevoked() || $actor->isAnonymized()) {
            throw new InvalidArgumentException('Ручное объединение доступно только подтверждённому суперадминистратору.');
        }

        $users = User::query()->whereIn('id', $ids)->orderBy('id')->with('profile')->get();
        if ($users->count() !== count($ids) || $users->contains(fn (User $u): bool => $u->canonical_user_id !== null
            || $u->isIdentityAuthenticationRevoked() || $u->isAnonymized() || $u->system_role === Role::SYSTEM)) {
            throw new InvalidArgumentException('Выберите только самостоятельные, не удалённые и не системные аккаунты.');
        }
        $protected = $users->filter(fn (User $u): bool => $u->system_role === Role::SUPERADMIN);
        if ($protected->isNotEmpty()) {
            if ($protected->count() !== 1 || (int) $protected->first()->id !== (int) $actor->id) {
                throw new InvalidArgumentException('Нельзя присоединять другого суперадминистратора или объединять двух суперадминистраторов.');
            }
            if ($primaryId !== null && $primaryId !== (int) $actor->id) {
                throw new InvalidArgumentException('Суперадминистратор может быть только основным аккаунтом.');
            }
            $primaryId = (int) $actor->id;
        }
        $primary = $primaryId === null ? null : $users->firstWhere('id', $primaryId);
        if ($primaryId !== null && ! $primary) {
            throw new InvalidArgumentException('Основной аккаунт должен входить в выбранную группу.');
        }
        if ($primary && ! $primary->isBlocked() && $users->contains(fn (User $u): bool => $u->isBlocked())) {
            throw new InvalidArgumentException('Заблокированный аккаунт должен остаться основным. Обойти блокировку объединением нельзя.');
        }
        if ($primary && $primary->system_role === Role::SUPERADMIN && (! $primary->password || $primary->is_temporary_password)) {
            throw new InvalidArgumentException('Для защищённого объединения нужен собственный постоянный пароль.');
        }
        $rows = [];
        $fingerprint = [];
        $allContacts = collect();
        foreach ($users as $user) {
            $family = $user->identityIds();
            $contacts = $user->identityContactsQuery()->orderBy('id')->when($lock, fn ($q) => $q->lockForUpdate())->get();
            $telegram = TelegramAccount::query()->whereIn('user_id', $family)->orderBy('id')->when($lock, fn ($q) => $q->lockForUpdate())->get();
            $vk = VkAccount::query()->whereIn('user_id', $family)->orderBy('id')->when($lock, fn ($q) => $q->lockForUpdate())->get();
            $rows[] = ['user' => $user, 'contacts' => $contacts, 'telegram' => $telegram, 'vk' => $vk];
            $fingerprint[] = [
                $user->id, $user->username, $user->nickname, $user->system_role->value, $user->status->value, $family,
                $contacts->map(fn (Contact $c): array => [$c->id, $c->contactable_id, $c->type->value, $c->value, $c->verified_at?->toISOString(), $c->is_primary, $c->is_public])->all(),
                $telegram->map(fn ($b): array => [$b->id, $b->user_id, $b->telegram_user_id])->all(),
                $vk->map(fn ($b): array => [$b->id, $b->user_id, $b->vk_user_id])->all(),
            ];
            $allContacts = $allContacts->concat($contacts);
        }
        $primaryFamily = $primary?->identityIds() ?? [];
        $combined = $allContacts->groupBy(fn (Contact $c): string => $this->contacts->contactKey($c))
            ->map(fn ($group) => $group->sortBy(fn (Contact $c): array => [
                $c->hasBeenVerified() ? 0 : 1,
                in_array((int) $c->contactable_id, $primaryFamily, true) ? 0 : 1,
                $c->is_primary ? 0 : 1, (int) $c->id,
            ])->first())->values();

        return [
            'ids' => $ids, 'primary' => $primary, 'rows' => $rows, 'combined' => $combined,
            'protected' => $protected->isNotEmpty(),
            'elevated' => $users->contains(fn (User $u): bool => $u->system_role !== Role::USER),
            'fingerprint' => hash('sha256', json_encode($fingerprint, JSON_THROW_ON_ERROR)),
        ];
    }

    public function token(User $actor, array $review): string
    {
        if (! $review['primary']) {
            throw new InvalidArgumentException('Выберите основной аккаунт.');
        }

        return Crypt::encryptString(json_encode([
            'actor' => (int) $actor->id,
            'ids' => $review['ids'],
            'primary' => (int) $review['primary']->id,
            'fingerprint' => $review['fingerprint'],
            'expires' => now()->addMinutes(15)->timestamp,
        ], JSON_THROW_ON_ERROR));
    }

    public function selection(User $actor, string $token): array
    {
        try {
            $selection = json_decode(Crypt::decryptString($token), true, flags: JSON_THROW_ON_ERROR);
        } catch (DecryptException|\JsonException) {
            throw new InvalidArgumentException('Подтверждение устарело. Откройте сравнение повторно.');
        }
        if (($selection['actor'] ?? null) !== (int) $actor->id || ($selection['expires'] ?? 0) <= now()->timestamp) {
            throw new InvalidArgumentException('Подтверждение устарело. Откройте сравнение повторно.');
        }

        return $selection;
    }

    public function execute(User $actor, string $token, string $reason, bool $confirmed, bool $privilegedConfirmed, #[\SensitiveParameter] ?string $currentPassword = null): User
    {
        $reason = trim($reason);
        if (! $confirmed || $reason === '' || mb_strlen($reason) > 1000) {
            throw new InvalidArgumentException('Укажите основание и подтвердите объединение.');
        }
        $selection = $this->selection($actor, $token);
        $ids = $this->normalizeIds($selection['ids']);
        $primaryId = (int) $selection['primary'];
        if (! in_array($primaryId, $ids, true)) {
            throw new InvalidArgumentException('Некорректное направление объединения.');
        }

        return DB::transaction(function () use ($actor, $selection, $ids, $primaryId, $reason, $privilegedConfirmed, $currentPassword): User {
            // Existing pair handlers lock candidates first. Match that ordering
            // before taking ordered locks on the entire selected identity family.
            $sourceIds = array_values(array_diff($ids, [$primaryId]));
            UserDuplicate::query()->where(function ($q) use ($primaryId, $sourceIds): void {
                $q->where(fn ($pair) => $pair->where('user_id', $primaryId)->whereIn('duplicate_user_id', $sourceIds))
                    ->orWhere(fn ($pair) => $pair->where('duplicate_user_id', $primaryId)->whereIn('user_id', $sourceIds));
            })->orderBy('id')->lockForUpdate()->get();
            User::withTrashed()->where(fn ($q) => $q->whereIn('id', [...$ids, (int) $actor->id])
                ->orWhereIn('canonical_user_id', $ids))->orderBy('id')->lockForUpdate()->get();

            $review = $this->review($actor, $ids, $primaryId, lock: true);
            if (! hash_equals($selection['fingerprint'], $review['fingerprint'])) {
                throw new InvalidArgumentException('Данные выбранных аккаунтов изменились. Проверьте сравнение повторно.');
            }
            if ($review['elevated'] && ! $privilegedConfirmed) {
                throw new InvalidArgumentException('Отдельно подтвердите объединение аккаунтов с расширенными правами.');
            }
            $primary = $review['primary'];
            $batch = (string) Str::uuid();
            foreach ($sourceIds as $sourceId) {
                $source = User::query()->findOrFail($sourceId);
                $candidate = $this->detector->observeEvidence(
                    $primary, $source, UserDuplicateEvidenceTypeEnum::MANUAL, $batch,
                    ['source' => 'backoffice_manual_group', 'actor_user_id' => (int) $actor->id, 'reason' => $reason, 'group_id' => $batch],
                );
                if (! $candidate) {
                    throw new InvalidArgumentException('Состав группы изменился. Объединение отменено.');
                }
                $candidate->forceFill(['metadata' => array_replace($candidate->metadata ?? [], [
                    'manual_merge_group_id' => $batch, 'manual_merge_reason' => $reason, 'manual_merge_user_ids' => $ids,
                ])])->save();
                $primary = $this->merge->merge($candidate, $primaryId, $actor, privilegedConfirmed: $privilegedConfirmed, currentPassword: $currentPassword);
            }

            return $primary;
        });
    }
}
