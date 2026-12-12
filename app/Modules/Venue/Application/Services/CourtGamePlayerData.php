<?php

namespace App\Modules\Venue\Application\Services;

use App\Modules\Event\Domain\Enums\GameStatisticsStatusEnum;
use App\Modules\Event\Domain\Models\GamePlayerStatistic;
use App\Modules\Identity\Application\Services\UserOperationalPermissionChecker;
use App\Modules\Identity\Domain\Enums\UserOperationalPermissionEnum;
use App\Modules\Identity\Domain\Models\User;

final class CourtGamePlayerData
{
    /** A local session snapshot, never a write to the player's profile. */
    public function forViewer(?User $viewer): ?array
    {
        if (! $viewer || $viewer->isBlocked() || $viewer->trashed()) {
            return null;
        }

        $user = $viewer->canonical();
        $user->loadMissing(['profile.activeAvatar', 'playerObjectiveAssessment']);
        $assessment = $user->playerObjectiveAssessment;
        $freeThrow = GamePlayerStatistic::query()
            ->whereIn('user_id', $user->identityIds())
            ->whereHas('game', fn ($query) => $query->where('statistics_status', GameStatisticsStatusEnum::CONFIRMED->value))
            ->selectRaw('COALESCE(SUM(free_throw_made), 0) as made, COALESCE(SUM(free_throw_attempted), 0) as attempted')
            ->first();

        return [
            'id' => (int) $user->id,
            'name' => $user->nickname ?: $user->username,
            'avatar' => $user->profile?->avatarUrl(),
            'canOverride' => $user->isConfirmed() && app(UserOperationalPermissionChecker::class)
                ->allows($user, UserOperationalPermissionEnum::OVERRIDE_COURT_GAME_SKILLS),
            'skills' => app(CourtGameShotProgress::class)->skills($user, [
                'three' => $assessment?->long_range_shooting === null ? null : (float) $assessment->long_range_shooting,
                'mid' => $assessment?->mid_range_shooting === null ? null : (float) $assessment->mid_range_shooting,
                'freeThrow' => (int) $freeThrow->attempted > 0
                    ? round(min(10, max(0, 10 * $freeThrow->made / $freeThrow->attempted)), 2) : null,
                // Objective speed is not measured by the existing match statistics.
                'speed' => null,
            ]),
        ];
    }
}
