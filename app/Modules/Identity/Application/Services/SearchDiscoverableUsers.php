<?php

namespace App\Modules\Identity\Application\Services;

use App\Modules\Identity\Domain\Enums\UserPrivacySettingTypeEnum;
use App\Modules\Identity\Domain\Enums\UserPrivacyVisibilityEnum;
use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

final class SearchDiscoverableUsers
{
    public function __construct(
        private readonly UserPrivacyAccessService $privacy,
        private readonly UserConnectionAccessService $connections,
    ) {}

    /**
     * @param  array<int>  $excludeUserIds
     * @return Collection<int, User>
     */
    public function handle(
        User $viewer,
        string $query,
        array $excludeUserIds = [],
        int $limit = 15,
        ?UserPrivacySettingTypeEnum $requiredAccess = null,
        ?UserStatusEnum $requiredStatus = null,
        ?Closure $alternateRequiredAccess = null,
    ): Collection {
        $viewer = $viewer->canonical();
        $rawQuery = trim($query);
        $normalizedQuery = mb_strtolower($rawQuery);

        if (mb_strlen($normalizedQuery) < 2) {
            return collect();
        }

        return $this->baseQuery($viewer, $excludeUserIds, $requiredAccess, $requiredStatus, $alternateRequiredAccess)
            ->where(function (Builder $userQuery) use ($normalizedQuery, $rawQuery): void {
                $userQuery
                    ->whereRaw('LOWER(username) LIKE ?', ["%{$normalizedQuery}%"])
                    ->orWhereLike('username', "%{$rawQuery}%")
                    ->orWhereRaw('LOWER(nickname) LIKE ?', ["%{$normalizedQuery}%"])
                    ->orWhereLike('nickname', "%{$rawQuery}%")
                    ->orWhereHas('profile', function (Builder $profileQuery) use ($normalizedQuery, $rawQuery): void {
                        $profileQuery
                            ->whereRaw('LOWER(first_name) LIKE ?', ["%{$normalizedQuery}%"])
                            ->orWhereRaw('LOWER(last_name) LIKE ?', ["%{$normalizedQuery}%"])
                            ->orWhereLike('first_name', "%{$rawQuery}%")
                            ->orWhereLike('last_name', "%{$rawQuery}%");
                    });
            })
            ->orderBy('username')
            ->limit($limit * 4)
            ->get()
            ->filter(function (User $candidate) use ($viewer, $normalizedQuery): bool {
                if (! $this->privacy->allows($candidate, $viewer, UserPrivacySettingTypeEnum::DISCOVERABILITY)) {
                    return false;
                }
                // Do not allow guessing a private first or last name via picker matches.
                foreach ([$candidate->username, $candidate->nickname] as $handle) {
                    if ($handle !== null && str_contains(mb_strtolower($handle), $normalizedQuery)) {
                        return true;
                    }
                }
                return $this->privacy->allows($candidate, $viewer, UserPrivacySettingTypeEnum::PROFILE)
                    && collect([$candidate->profile?->first_name, $candidate->profile?->last_name])
                        ->contains(fn ($name) => $name !== null && str_contains(mb_strtolower($name), $normalizedQuery));
            })
            ->take($limit)
            ->values();
    }

    public function displayName(User $candidate, User $viewer): string
    {
        if ($this->privacy->allows($candidate, $viewer, UserPrivacySettingTypeEnum::PROFILE)) {
            $name = trim(($candidate->profile?->first_name ?? '').' '.($candidate->profile?->last_name ?? ''));
            if ($name !== '') {
                return $name;
            }
        }

        return $candidate->nickname ?: $candidate->username ?: 'Пользователь #'.$candidate->id;
    }

    public function findVisibleById(
        User $viewer,
        int $userId,
        ?UserPrivacySettingTypeEnum $requiredAccess = null,
        ?UserStatusEnum $requiredStatus = null,
    ): ?User {
        $viewer = $viewer->canonical();
        $candidate = User::query()->find($userId)?->canonical();

        if ($candidate === null) {
            return null;
        }

        $found = $this->baseQuery($viewer, [], $requiredAccess, $requiredStatus)
            ->whereKey($candidate->id)
            ->first();

        return $found !== null && $this->privacy->allows(
            $found,
            $viewer,
            UserPrivacySettingTypeEnum::DISCOVERABILITY,
        ) ? $found : null;
    }

    /**
     * @param  array<int>  $excludeUserIds
     * @return Builder<User>
     */
    private function baseQuery(
        User $viewer,
        array $excludeUserIds,
        ?UserPrivacySettingTypeEnum $requiredAccess,
        ?UserStatusEnum $requiredStatus,
        ?Closure $alternateRequiredAccess = null,
    ): Builder {
        $excludedCanonicalIds = $this->canonicalIds([
            (int) $viewer->id,
            ...array_map('intval', $excludeUserIds),
        ]);

        $query = User::query();
        if (config('features.invitations.directed_trust_privacy')
            && in_array($requiredAccess, [UserPrivacySettingTypeEnum::MESSAGES, UserPrivacySettingTypeEnum::GROUP_INVITATIONS], true)) {
            $query->whereNull('users.anonymized_at');
            app(RecordedTrustDirectory::class)->withoutBlocks($query, $viewer);
            if ($viewer->isBlocked() || $viewer->trashed() || $viewer->isAnonymized()) {
                $query->whereRaw('1 = 0');
            }
        }

        return $query
            ->where(function (Builder $query): void {
                $query->whereNull('personal_data_distribution_required_at')
                    ->orWhereNotNull('personal_data_distribution_setup_completed_at');
            })
            ->with('profile')
            ->whereNull('canonical_user_id')
            ->when(
                $excludedCanonicalIds !== [],
                fn (Builder $query) => $query->whereNotIn('id', $excludedCanonicalIds),
            )
            ->when(
                $requiredStatus !== null,
                fn (Builder $query) => $query->where('status', $requiredStatus->value),
                fn (Builder $query) => $query->where('status', '!=', UserStatusEnum::BLOCKED->value),
            )
            ->where(fn (Builder $privacyQuery) => $this->applyPrivacyFilter(
                $privacyQuery,
                $viewer,
                UserPrivacySettingTypeEnum::DISCOVERABILITY,
            ))
            ->when($requiredAccess !== null, fn (Builder $userQuery) => $userQuery
                ->where(function (Builder $accessQuery) use ($viewer, $requiredAccess, $alternateRequiredAccess): void {
                    $accessQuery->where(fn (Builder $privacyQuery) => $this->applyPrivacyFilter(
                        $privacyQuery,
                        $viewer,
                        $requiredAccess,
                    ));
                    if ($alternateRequiredAccess !== null) {
                        // Caller-supplied EXISTS alternative is strictly grouped with the
                        // permission filter; it cannot bypass profile/discoverability.
                        $accessQuery->orWhere($alternateRequiredAccess);
                    }
                }));
    }

    /**
     * @param  list<int>  $userIds
     * @return list<int>
     */
    private function canonicalIds(array $userIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $userIds), fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }

        $resolved = User::query()
            ->whereIn('id', $ids)
            ->get()
            ->map(fn (User $user): int => (int) $user->canonical()->id)
            ->all();

        return array_values(array_unique([...$ids, ...$resolved]));
    }

    /** @param Builder<User> $query */
    private function applyPrivacyFilter(
        Builder $query,
        User $viewer,
        UserPrivacySettingTypeEnum $type,
    ): void {
        $defaultVisibility = $type->defaultVisibility();
        $viewerIdentityIds = $viewer->identityIds();
        $connectedUserIds = in_array($type, [UserPrivacySettingTypeEnum::MESSAGES, UserPrivacySettingTypeEnum::GROUP_INVITATIONS], true)
            ? $this->connections->connectedCanonicalIds($viewer)
            : [];

        $query
            ->where(function (Builder $missingSettingQuery) use ($type, $defaultVisibility): void {
                $missingSettingQuery
                    ->whereDoesntHave('privacySettings', fn ($settingQuery) => $settingQuery
                        ->where('type', $type->value))
                    ->when(
                        $defaultVisibility !== UserPrivacyVisibilityEnum::EVERYONE,
                        fn (Builder $query) => $query->whereRaw('1 = 0'),
                    );
            })
            ->orWhereHas('privacySettings', fn ($settingQuery) => $settingQuery
                ->where('type', $type->value)
                ->where(function ($visibilityQuery) use ($viewerIdentityIds, $connectedUserIds): void {
                    $visibilityQuery
                        ->where('visibility', UserPrivacyVisibilityEnum::EVERYONE->value)
                        ->orWhere(function ($selectedQuery) use ($viewerIdentityIds): void {
                            $selectedQuery
                                ->where('visibility', UserPrivacyVisibilityEnum::SELECTED_USERS->value)
                                ->whereHas('allowedUsers', fn ($allowedQuery) => $allowedQuery
                                    ->whereKey($viewerIdentityIds));
                        })
                        ->orWhere(function ($connectionsQuery) use ($connectedUserIds): void {
                            $connectionsQuery
                                ->where('visibility', UserPrivacyVisibilityEnum::MY_CONNECTIONS->value)
                                ->whereHas('user', fn ($users) => $users->whereKey($connectedUserIds));
                        });
                }));
    }
}
