<?php

namespace App\Modules\Identity\Application\Services;

use App\Modules\Identity\Domain\Enums\UserPrivacySettingTypeEnum;
use App\Modules\Identity\Domain\Enums\UserPrivacyVisibilityEnum;
use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\PersonalNotes\Application\Services\PersonalNotesStore;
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

        $tagMatches = $this->tagMatches($viewer, $rawQuery);
        $candidates = $this->baseQuery($viewer, $excludeUserIds, $requiredAccess, $requiredStatus, $alternateRequiredAccess);
        $this->applyTextSearch($candidates, $rawQuery, $tagMatches);

        return $candidates->orderBy('username')
            ->limit($limit * 4)
            ->get()
            ->filter(fn (User $candidate): bool =>
                $this->privacy->allows($candidate, $viewer, UserPrivacySettingTypeEnum::DISCOVERABILITY)
                && $this->matchesText($candidate, $viewer, $rawQuery, $tagMatches))
            ->take($limit)
            ->values();
    }

    /** @return array<int, true> Only the viewer's own tags, never another owner's tags. */
    public function tagMatches(?User $viewer, string $search): array
    {
        if ($viewer === null || trim($search) === '' || $viewer->isBlocked()
            || $viewer->canonical()->isBlocked() || $viewer->canonical()->trashed()) {
            return [];
        }

        return array_fill_keys(app(PersonalNotesStore::class)
            ->catalogEntityIdsBySearch($viewer, 'user', $search)
            ->pluck('personal_notes.entity_id')->all(), true);
    }

    /** Narrow candidates before projection; callers retain their own access policies. */
    public function applyTextSearch(Builder $query, string $search, array $tagMatches = []): Builder
    {
        $raw = $this->normalizedText($search, false);
        $lower = mb_strtolower($raw);
        $pattern = static fn (string $value): string => '%'.strtr($value, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
        $rawPattern = $pattern($raw);
        $lowerPattern = $pattern($lower);

        return $query->where(function (Builder $users) use ($rawPattern, $lowerPattern, $tagMatches): void {
            foreach (['username', 'nickname'] as $column) {
                $users->orWhereRaw("LOWER($column) LIKE ? ESCAPE '!'", [$lowerPattern])
                    ->orWhereRaw("$column LIKE ? ESCAPE '!'", [$rawPattern]);
            }
            $users->orWhereHas('profile', function (Builder $profile) use ($rawPattern, $lowerPattern): void {
                foreach (['first_name', 'last_name', "(COALESCE(first_name, '') || ' ' || COALESCE(last_name, ''))",
                    "(COALESCE(last_name, '') || ' ' || COALESCE(first_name, ''))"] as $expression) {
                    $profile->orWhereRaw("LOWER($expression) LIKE ? ESCAPE '!'", [$lowerPattern])
                        ->orWhereRaw("$expression LIKE ? ESCAPE '!'", [$rawPattern]);
                }
            });
            if ($tagMatches !== []) {
                $users->orWhereIn('users.id', array_keys($tagMatches));
            }
        });
    }

    /** Do not infer closed profile names or disclose another person's tag dictionary. */
    public function matchesText(User $candidate, ?User $viewer, string $search, array $tagMatches = []): bool
    {
        $needle = $this->normalizedText($search);
        foreach ([$candidate->username, $candidate->nickname] as $handle) {
            if ($handle !== null && str_contains($this->normalizedText($handle), $needle)) {
                return true;
            }
        }
        if (! $this->privacy->allows($candidate, $viewer, UserPrivacySettingTypeEnum::PROFILE)) {
            return false;
        }
        if (isset($tagMatches[$candidate->id])) {
            return true;
        }

        $first = $candidate->profile?->first_name ?? '';
        $last = $candidate->profile?->last_name ?? '';
        foreach ([$first, $last, "$first $last", "$last $first"] as $name) {
            if (str_contains($this->normalizedText($name), $needle)) {
                return true;
            }
        }

        return false;
    }

    private function normalizedText(string $value, bool $lowercase = true): string
    {
        $value = trim(preg_replace('/\\s+/u', ' ', $value) ?? $value);

        return $lowercase ? mb_strtolower($value) : $value;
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
