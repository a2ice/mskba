<?php

namespace App\Modules\Identity\Application\UseCases;

use App\Modules\Audit\Domain\Models\AuditLog;
use App\Modules\Identity\Application\Services\CurrentActorResolver;
use App\Modules\Identity\Domain\Enums\UserPrivacySettingTypeEnum as Type;
use App\Modules\Identity\Domain\Enums\UserPrivacyVisibilityEnum as Visibility;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Identity\Domain\Models\UserPrivacySetting;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class AdminUpdateUserPrivacySettingHandler
{
    /** @return array{visibility:string,allowed_user_ids:list<int>,admin_public_access:bool,version:string} */
    public function snapshot(User $actor, User $target, Type $type): array
    {
        $actor = $actor->canonical();
        $target = $target->canonical();
        $this->authorize($actor, $target);

        return $this->state($target, $type);
    }

    /** @return array{visibility:string,allowed_user_ids:list<int>,admin_public_access:bool,version:string} */
    private function state(User $target, Type $type): array
    {
        $setting = $target->privacySettings()->where('type', $type->value)->first();
        $visibility = $setting?->visibility ?? $type->defaultVisibility();
        $ids = $setting?->allowedUsers()->pluck('users.id')->map(fn ($id): int => (int) $id)->sort()->values()->all() ?? [];

        return [
            'visibility' => $visibility->value,
            'allowed_user_ids' => $ids,
            'admin_public_access' => (bool) $setting?->admin_public_access,
            'version' => hash('sha256', json_encode([$target->id, $type->value, $setting?->id, $visibility->value, $ids, (bool) $setting?->admin_public_access], JSON_THROW_ON_ERROR)),
        ];
    }

    private function authorize(User $actor, User $target): void
    {
        if ($target->trashed() || $actor->trashed() || $actor->isBlocked()) {
            throw new AuthorizationException('Нет доступа к настройкам приватности.');
        }

        app(AdminEditPersonalProfileHandler::class)->authorize($actor, $target);
    }

    /** @param list<int|string> $allowedUserIds */
    public function handle(User $actor, User $target, Type $type, Visibility $visibility, array $allowedUserIds, string $reason, string $expectedVersion, bool $adminPublicAccess = false): bool
    {
        $actor = $actor->canonical();
        $target = $target->canonical();
        $this->authorize($actor, $target);
        $reason = trim($reason);

        Validator::make(['reason' => $reason, 'allowed_user_ids' => $allowedUserIds, 'version' => $expectedVersion], [
            'reason' => ['required', 'string', 'min:10', 'max:500'],
            'allowed_user_ids' => ['array', 'max:100'],
            'allowed_user_ids.*' => ['integer', 'distinct', 'min:1'],
            'version' => ['required', 'string', 'size:64'],
        ])->validate();

        if ($visibility === Visibility::MY_CONNECTIONS && ! in_array($type, [Type::MESSAGES, Type::GROUP_INVITATIONS], true)) {
            throw ValidationException::withMessages(['visibility' => 'Режим «Мои связи» доступен только для сообщений и приглашений.']);
        }

        $adminPublicAccess = $adminPublicAccess && $type->requiresDistributionConsent() && $visibility === Visibility::EVERYONE;

        return DB::transaction(function () use ($actor, $target, $type, $visibility, $allowedUserIds, $reason, $expectedVersion, $adminPublicAccess): bool {
            $locked = User::query()->whereIn('id', [$actor->id, $target->id])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $actor = $locked->get($actor->id);
            $target = $locked->get($target->id);
            if ($actor === null || $target === null || $actor->canonical_user_id !== null || $target->canonical_user_id !== null) {
                throw ValidationException::withMessages(['visibility' => 'Аккаунт изменился. Откройте настройки заново.']);
            }
            $this->authorize($actor, $target);
            $before = $this->state($target, $type);
            if (! hash_equals($before['version'], $expectedVersion)) {
                throw ValidationException::withMessages(['visibility' => 'Настройка изменилась. Откройте её заново.']);
            }

            $ids = [];
            if ($visibility === Visibility::SELECTED_USERS) {
                $requested = array_map('intval', $allowedUserIds);
                $users = User::query()->whereIn('id', $requested)->get();
                if ($requested === [] || $users->count() !== count($requested)) {
                    throw ValidationException::withMessages(['allowed_user_ids' => 'Выберите существующих пользователей.']);
                }
                foreach ($users as $user) {
                    $canonical = $user->canonical();
                    if ($user->isBlocked() || $canonical->trashed() || $canonical->isBlocked() || $canonical->id === $target->id || in_array((int) $canonical->id, $ids, true)) {
                        throw ValidationException::withMessages(['allowed_user_ids' => 'Недопустимый пользователь или повтор идентификатора.']);
                    }
                    $ids[] = (int) $canonical->id;
                }
                sort($ids);
            }

            if ($before['visibility'] === $visibility->value && $before['allowed_user_ids'] === $ids && $before['admin_public_access'] === $adminPublicAccess) {
                return false;
            }

            // Administrative settings do not manufacture user consent.
            // Public disclosure without consent needs an explicit, audited independent basis.
            $setting = UserPrivacySetting::query()->updateOrCreate(
                ['user_id' => $target->id, 'type' => $type->value],
                ['visibility' => $visibility->value, 'admin_public_access' => $adminPublicAccess],
            );
            $setting->allowedUsers()->sync($ids);

            AuditLog::query()->create([
                'actor_id' => app(CurrentActorResolver::class)->resolve($actor, null)?->id,
                'auditable_type' => User::class,
                'auditable_id' => $target->id,
                'event' => 'admin_user_privacy_changed',
                'old_values' => ['type' => $type->value, 'visibility' => $before['visibility'], 'allowed_user_ids' => $before['allowed_user_ids'], 'admin_public_access' => $before['admin_public_access']],
                'new_values' => ['type' => $type->value, 'visibility' => $visibility->value, 'allowed_user_ids' => $ids, 'admin_public_access' => $adminPublicAccess],
                'metadata' => ['reason' => $reason, 'admin_user_id' => $actor->id],
            ]);

            return true;
        }, 3);
    }
}
