<?php

namespace App\Modules\Venue\Application\Services;

use App\Modules\Event\Domain\Enums\GameStatisticsStatusEnum;
use App\Modules\Event\Domain\Models\GamePlayerStatistic;
use App\Modules\Identity\Application\Services\UserOperationalPermissionChecker;
use App\Modules\Identity\Domain\Enums\UserOperationalPermissionEnum;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Identity\Application\Services\UserPrivacyAccessService;
use App\Modules\Identity\Domain\Enums\UserPrivacySettingTypeEnum as Privacy;

final class CourtGamePlayerData
{
    /** Only expose proportions to viewers allowed to see the physical profile. */
    public function buildFor(User $subject, ?User $viewer): ?array
    {
        if ($subject->id !== $viewer?->id) {
            $access = app(UserPrivacyAccessService::class);
            if (! $subject->hasActiveRole('player')
                || ! $access->allows($subject, $viewer, Privacy::PROFILE)
                || ! $access->allows($subject, $viewer, Privacy::ROLE_PLAYER)
                || ! $access->allows($subject, $viewer, Privacy::PLAYER_CHARACTERISTICS)) {
                return null;
            }
        }

        $profile = $subject->playerProfile;
        if (! $profile) return null;

        $height = max(100, min(250, $profile->height_cm ?: 185));
        $scale = $height / 185;
        $weight = $profile->weight_kg ?: 80 * $scale ** 2;
        $shape = match ($profile->body_type?->value) {
            'slim' => 0.94,
            'athletic' => 1.04,
            'muscular', 'stocky', 'large' => 1.08,
            default => 1.0,
        };

        return ['height' => round($scale, 3), 'width' => round(max(0.7, min(1.45, sqrt($weight / 80) * $shape)), 3)];
    }

    /** A local session snapshot, never a write to the player's profile. */
    public function forViewer(?User $viewer): ?array
    {
        if (! $viewer || $viewer->isBlocked() || $viewer->trashed()) {
            return null;
        }

        $user = $viewer->canonical();
        $user->loadMissing(['profile.activeAvatar', 'playerObjectiveAssessment', 'playerProfile.selfAssessment']);
        $assessment = $user->playerObjectiveAssessment;
        $settings = $user->playerProfile?->selfAssessment;
        $freeThrow = GamePlayerStatistic::query()
            ->whereIn('user_id', $user->identityIds())
            ->whereHas('game', fn ($query) => $query->where('statistics_status', GameStatisticsStatusEnum::CONFIRMED->value))
            ->selectRaw('COALESCE(SUM(free_throw_made), 0) as made, COALESCE(SUM(free_throw_attempted), 0) as attempted')
            ->first();

        return [
            'id' => (int) $user->id,
            'name' => $user->nickname ?: $user->username,
            'build' => $this->buildFor($user, $user),
            'avatar' => $user->profile?->avatarUrl(),
            'canOverride' => $user->isConfirmed() && app(UserOperationalPermissionChecker::class)
                ->allows($user, UserOperationalPermissionEnum::OVERRIDE_COURT_GAME_SKILLS),
            'skills' => app(CourtGameShotProgress::class)->skills($user, [
                'three' => $assessment?->long_range_shooting === null ? null : (float) $assessment->long_range_shooting,
                'mid' => $assessment?->mid_range_shooting === null ? null : (float) $assessment->mid_range_shooting,
                'freeThrow' => (int) $freeThrow->attempted > 0
                    ? round(min(10, max(0, 10 * $freeThrow->made / $freeThrow->attempted)), 2) : null,
                'speed' => $settings?->speed,
                'defense' => $settings?->defense ?? $assessment?->defense,
                'handling' => $settings?->ball_handling,
                'stamina' => $settings?->stamina ?? $assessment?->stamina,
            ]),
        ];
    }
}
