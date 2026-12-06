<?php

namespace App\Modules\Event\Application\Services;

use App\Modules\Event\Domain\Enums\EventParticipantStatusEnum;
use App\Modules\Event\Domain\Enums\EventResponsibilityPermissionEnum as Permission;
use App\Modules\Event\Domain\Enums\EventStatusEnum;
use App\Modules\Event\Domain\Enums\GameLineupRoleEnum;
use App\Modules\Event\Domain\Enums\GameRosterStatusEnum;
use App\Modules\Event\Domain\Enums\GameStatisticsModeEnum;
use App\Modules\Event\Domain\Enums\GameStatisticsStatusEnum;
use App\Modules\Event\Domain\Enums\GameStatusEnum;
use App\Modules\Event\Domain\Events\EventChanged;
use App\Modules\Event\Domain\Events\GameStatisticsConfirmed;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Event\Domain\Models\EventParticipant;
use App\Modules\Event\Domain\Models\Game;
use App\Modules\Event\Domain\Models\GameHistoricalCorrection;
use App\Modules\Event\Domain\Models\GamePlayerStatistic;
use App\Modules\Event\Domain\Models\GameSide;
use App\Modules\Identity\Domain\Models\Actor;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Invitation\Domain\Models\AccountInvitation;
use App\Modules\Team\Domain\Models\Team;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Append-only audit for an omitted player who actually played as a substitute.
 * Never reopen a finished game, edit its score, change the starting lineup,
 * or use the ordinary recruitment/statistics update endpoints.
 */
final class GameHistoricalCorrectionService
{
    public function __construct(private readonly EventManagementAccess $access) {}

    /** @param array<string,int>|null $statistics Complete known box score, or unknown. */
    public function propose(Game $game, Actor $actor, AccountInvitation $invitation,
        string $slot, string $reason, ?array $statistics = null): GameHistoricalCorrection
    {
        $reason = trim($reason);
        if (! in_array($slot, ['A', 'B'], true) || $reason === '' || mb_strlen($reason) > 2000) {
            throw ValidationException::withMessages(['reason' => 'Укажите сторону и причину корректировки (до 2000 символов).']);
        }
        $statistics = $this->normalize($statistics);

        return DB::transaction(function () use ($game, $actor, $invitation, $slot, $reason, $statistics): GameHistoricalCorrection {
            [$event, $game] = $this->lockGame($game);
            $this->authorize($event, $actor, false);
            [$source, $participant, $side] = $this->validateAddition($event, $game, $invitation->id, $slot, $statistics);
            abort_if(GameHistoricalCorrection::query()->where('game_id', $game->id)
                ->where('invitation_id', $source->id)->where('status', 'pending')->exists(), 409);
            $before = $this->snapshot($game);

            return GameHistoricalCorrection::query()->create([
                'game_id' => $game->id, 'invitation_id' => $source->id,
                'proposed_by_actor_id' => $actor->id, 'status' => 'pending',
                'base_version' => (int) $game->statistics_version,
                'base_fingerprint' => $this->fingerprint($before),
                'before_snapshot' => $before, 'reason' => $reason,
                'proposal' => [
                    'event_participant_id' => $participant->id,
                    'user_id' => $participant->user_id,
                    'side_id' => $side->id, 'slot' => $slot,
                    'statistics' => $statistics,
                    'lineup_role' => GameLineupRoleEnum::BENCH->value,
                ],
            ]);
        }, 3);
    }

    public function decide(Game $game, Actor $actor, int $correctionId, bool $approve): GameHistoricalCorrection
    {
        return DB::transaction(function () use ($game, $actor, $correctionId, $approve): GameHistoricalCorrection {
            [$event, $game] = $this->lockGame($game);
            $this->authorize($event, $actor, true);
            $correction = GameHistoricalCorrection::query()->where('game_id', $game->id)
                ->lockForUpdate()->findOrFail($correctionId);
            $target = $approve ? 'applied' : 'rejected';
            if ($correction->status === $target) {
                return $correction;
            }
            abort_unless($correction->status === 'pending', 409);
            if (! $approve) {
                $correction->update(['status' => $target, 'confirmed_by_actor_id' => $actor->id, 'decided_at' => now()]);

                return $correction;
            }
            // Never approve against a different game snapshot, even if a
            // legacy writer failed to increment the statistics version.
            abort_unless($correction->base_version === (int) $game->statistics_version
                && hash_equals($correction->base_fingerprint, $this->fingerprint($this->snapshot($game))), 409);
            $proposal = $correction->proposal;
            $statistics = $this->normalize($proposal['statistics']);
            [, $participant, $side] = $this->validateAddition($event, $game,
                (int) $correction->invitation_id, $proposal['slot'], $statistics);
            abort_unless((int) $participant->id === (int) $proposal['event_participant_id']
                && (int) $participant->user_id === (int) $proposal['user_id']
                && (int) $side->id === (int) $proposal['side_id'], 409);

            $game->rosterEntries()->create([
                'game_side_id' => $side->id, 'user_id' => $participant->user_id,
                'source_event_participant_id' => $participant->id,
                'status' => GameRosterStatusEnum::PLAYED,
                'lineup_role' => GameLineupRoleEnum::BENCH, 'is_captain' => false,
                'locked_at' => now(),
            ]);
            if ($statistics !== null) {
                $game->playerStatistics()->create([
                    ...$statistics, 'game_side_id' => $side->id, 'user_id' => $participant->user_id,
                ]);
            }
            // Keep the original completion timestamp, original result, sides
            // and starting lineup. This is a new confirmed statistics revision.
            $game->update([
                'statistics_version' => (int) $game->statistics_version + 1,
                'statistics_confirmed_at' => now(),
                'statistics_confirmed_by_actor_id' => $actor->id,
            ]);
            $correction->update([
                'status' => $target, 'confirmed_by_actor_id' => $actor->id, 'decided_at' => now(),
                'after_snapshot' => $this->snapshot($game),
            ]);
            DB::afterCommit(static function () use ($game, $event): void {
                event(new GameStatisticsConfirmed($game->id));
                event(new EventChanged($event->id));
            });

            return $correction;
        }, 3);
    }

    /** Read-only preview; mutation paths recheck after locking. */
    public function canPropose(Event $event, Game $game, Actor $actor, bool $confirm = false): bool
    {
        return config('features.invitations.historical_game_corrections')
            && $this->eligible($event, $game, $game->sides()->orderBy('id')->get())
            && $this->hasAuthority($event, $actor, $confirm);
    }

    private function eligible(Event $event, Game $game, \Illuminate\Support\Collection $sides): bool
    {
        if ((int) $game->event_id !== (int) $event->id
            || ! in_array($event->status, [EventStatusEnum::PUBLISHED, EventStatusEnum::COMPLETED], true)
            || $game->status !== GameStatusEnum::COMPLETED
            || $game->statistics_status !== GameStatisticsStatusEnum::CONFIRMED
            || $game->actual_ended_at === null
            || $game->league_id !== null || $game->league_season_id !== null
            || $game->planned_team_a_id !== null || $game->planned_team_b_id !== null
            || $game->tournamentMatch()->withTrashed()->exists()
            || $sides->count() !== 2 || $sides->pluck('slot')->sort()->values()->all() !== ['A', 'B']
            || $sides->contains(fn (GameSide $side) => $side->score === null)) {
            return false;
        }
        foreach ($sides as $side) {
            if ($side->team_id !== null && ! Team::withTrashed()->whereKey($side->team_id)
                ->where('temporary_for_event_id', $event->id)->exists()) {
                return false;
            }
        }

        return true;
    }

    private function lockGame(Game $game): array
    {
        abort_unless(config('features.invitations.historical_game_corrections'), 404);
        $event = Event::query()->lockForUpdate()->findOrFail($game->event_id);
        $game = Game::query()->where('event_id', $event->id)->lockForUpdate()->findOrFail($game->id);
        $sides = $game->sides()->orderBy('id')->lockForUpdate()->get();
        abort_unless($this->eligible($event, $game, $sides), 409);

        return [$event, $game];
    }

    private function authorize(Event $event, Actor $actor, bool $confirm): void
    {
        abort_unless($this->hasAuthority($event, $actor, $confirm), 403);
    }

    private function hasAuthority(Event $event, Actor $actor, bool $confirm): bool
    {
        $user = $actor->user?->canonical();
        if ($user === null || ! $user->isConfirmed() || $user->trashed()
            || $user->isBlocked() || $user->isAnonymized()) {
            return false;
        }
        foreach ([Permission::MANAGE_MINI_GAME_ROSTER, Permission::MANAGE_MINI_GAME_STATISTICS] as $permission) {
            if (! $this->access->allows($event, $actor, $permission)) {
                return false;
            }
        }

        return ! $confirm || $this->access->allows($event, $actor, Permission::COMPLETE_MINI_GAME);
    }

    private function validateAddition(Event $event, Game $game, int $invitationId, string $slot, ?array $statistics): array
    {
        $source = AccountInvitation::query()->lockForUpdate()->findOrFail($invitationId);
        abort_unless($source->isEventAttendance() && (int) $source->scope_id === (int) $event->id
            && $source->status === 'completed' && $source->accepted_user_id !== null, 409);
        $user = User::query()->find($source->accepted_user_id)?->canonical();
        abort_unless($user !== null && $user->isConfirmed() && ! $user->isBlocked()
            && ! $user->trashed() && ! $user->isAnonymized(), 409);
        $ids = $user->identityIds();
        $historicalIds = static fn (User $root): array => User::withTrashed()
            ->where(fn ($query) => $query->whereKey($root->id)->orWhere('canonical_user_id', $root->id))
            ->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $history = $historicalIds($user);
        User::withTrashed()->whereIn('id', $history)->orderBy('id')->lockForUpdate()->get();
        $user->refresh();
        abort_unless(! $user->trashed() && $user->canonical_user_id === null && $user->identityIds() === $ids
            && $historicalIds($user) === $history
            && $user->isConfirmed() && ! $user->isBlocked() && ! $user->isAnonymized(), 409);

        $recorded = $source->events()->where('event', 'attendance_recorded')->sole()->details;
        $participant = EventParticipant::query()->where('event_id', $event->id)
            ->whereIn('user_id', $ids)->lockForUpdate()->findOrFail($recorded['event_participant_id'] ?? 0);
        abort_unless($participant->status === EventParticipantStatusEnum::CONFIRMED
            && $participant->confirmation_version === $event->participation_confirmation_version
            && $participant->hasPlayerRole(), 409);
        abort_if($game->rosterEntries()->whereIn('user_id', $history)->exists()
            || $game->playerStatistics()->whereIn('user_id', $history)->exists(), 409);
        $side = $game->sides()->where('slot', $slot)->firstOrFail();
        if ($statistics !== null) {
            abort_unless($game->statistics_mode === GameStatisticsModeEnum::FULL && $game->scoring_type !== null, 409);
            $known = $game->playerStatistics()->where('game_side_id', $side->id)->get()
                ->sum(fn (GamePlayerStatistic $row): int => $row->points($game->scoring_type));
            $new = (new GamePlayerStatistic($statistics))->points($game->scoring_type);
            if ($known + $new > (int) $side->score) {
                throw ValidationException::withMessages(['statistics' => 'Сумма известных очков игроков превышает подтверждённый счёт стороны.']);
            }
        }

        return [$source, $participant, $side];
    }

    private function normalize(?array $statistics): ?array
    {
        if ($statistics === null) {
            return null;
        }
        $fields = GamePlayerStatistic::COUNTING_FIELDS;
        if (array_diff($fields, array_keys($statistics)) !== [] || array_diff(array_keys($statistics), $fields) !== []) {
            throw ValidationException::withMessages(['statistics' => 'Укажите все известные показатели полного протокола или оставьте статистику неизвестной.']);
        }
        $result = [];
        foreach ($fields as $field) {
            $value = $statistics[$field];
            if (! is_int($value) || $value < 0 || $value > 32767) {
                throw ValidationException::withMessages(['statistics' => 'Показатели должны быть целыми неотрицательными числами.']);
            }
            $result[$field] = $value;
        }
        foreach (['close', 'mid', 'three', 'free_throw'] as $range) {
            if ($result[$range.'_made'] > $result[$range.'_attempted']) {
                throw ValidationException::withMessages(['statistics' => 'Попаданий не может быть больше попыток.']);
            }
        }

        return $result;
    }

    private function snapshot(Game $game): array
    {
        return [
            'game' => $game->only(['id', 'status', 'statistics_status', 'statistics_version',
                'statistics_confirmed_at', 'statistics_confirmed_by_actor_id', 'completed_at',
                'winner_game_side_id', 'side_a_size', 'side_b_size', 'scoring_type', 'statistics_mode']),
            'sides' => $game->sides()->orderBy('id')->get()->map(fn ($row) => $row->getAttributes())->all(),
            'roster' => $game->rosterEntries()->orderBy('id')->get()->map(fn ($row) => $row->getAttributes())->all(),
            'statistics' => $game->playerStatistics()->orderBy('id')->get()->map(fn ($row) => $row->getAttributes())->all(),
        ];
    }

    private function fingerprint(array $snapshot): string
    {
        return hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR));
    }
}
