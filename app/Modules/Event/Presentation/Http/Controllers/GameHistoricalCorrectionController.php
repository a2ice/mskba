<?php

namespace App\Modules\Event\Presentation\Http\Controllers;

use App\Modules\Event\Application\Services\GameHistoricalCorrectionService;
use App\Modules\Event\Domain\Enums\GameStatisticsModeEnum;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Event\Domain\Models\Game;
use App\Modules\Event\Domain\Models\GameHistoricalCorrection;
use App\Modules\Event\Domain\Models\GamePlayerStatistic;
use App\Modules\Identity\Application\Services\CurrentActorResolver;
use App\Modules\Identity\Domain\Models\Actor;
use App\Modules\Invitation\Domain\Models\AccountInvitation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

final class GameHistoricalCorrectionController
{
    private const HEADERS = [
        'Cache-Control' => 'private, no-store, max-age=0',
        'Referrer-Policy' => 'no-referrer',
        'X-Robots-Tag' => 'noindex, nofollow, noarchive',
    ];

    public function __construct(
        private readonly GameHistoricalCorrectionService $corrections,
        private readonly CurrentActorResolver $actors,
    ) {}

    public function index(Request $request, string $event, int $game): Response
    {
        [$parent, $record, $actor] = $this->context($request, $event, $game);
        // Only invitation references, not private profiles/contact details,
        // are exposed in this management view.
        $sources = $this->sources($parent)->latest('id')->get(['id', 'accepted_at']);
        $history = GameHistoricalCorrection::query()->where('game_id', $record->id)
            ->latest('id')->paginate(20);

        return response()->view('invitations.historical-game-corrections', [
            'event' => $parent, 'game' => $record,
            'sides' => $record->sides()->orderBy('slot')->get(),
            'sources' => $sources, 'history' => $history,
            'canConfirm' => $this->corrections->canPropose($parent, $record, $actor, true),
            'fullStatistics' => $record->statistics_mode === GameStatisticsModeEnum::FULL,
            'fields' => GamePlayerStatistic::COUNTING_FIELDS,
        ])->withHeaders(self::HEADERS);
    }

    public function store(Request $request, string $event, int $game): RedirectResponse
    {
        [$parent, $record, $actor] = $this->context($request, $event, $game);
        $rules = [
            'invitation_id' => ['required', 'integer', 'min:1'],
            'slot' => ['required', Rule::in(['A', 'B'])],
            'reason' => ['required', 'string', 'max:2000'],
            'statistics_mode' => ['required', Rule::in(['unknown', 'known'])],
        ];
        if ($request->input('statistics_mode') === 'known') {
            $rules['statistics'] = ['required', 'array:'.implode(',', GamePlayerStatistic::COUNTING_FIELDS)];
            foreach (GamePlayerStatistic::COUNTING_FIELDS as $field) {
                $rules['statistics.'.$field] = ['required', 'integer', 'between:0,32767'];
            }
        }
        $data = $request->validate($rules);
        $source = $this->sources($parent)->findOrFail((int) $data['invitation_id']);
        $statistics = $data['statistics_mode'] === 'known'
            ? array_map('intval', $data['statistics']) : null;
        $this->corrections->propose($record, $actor, $source, $data['slot'], $data['reason'], $statistics);

        return $this->back($parent, $record, 'Корректировка создана. Исходная статистика не изменена.');
    }

    public function decide(Request $request, string $event, int $game, int $correction): RedirectResponse
    {
        [$parent, $record, $actor] = $this->context($request, $event, $game);
        $data = $request->validate(['decision' => ['required', Rule::in(['approve', 'reject'])]]);
        $result = $this->corrections->decide($record, $actor, $correction, $data['decision'] === 'approve');

        return $this->back($parent, $record, $result->status === 'applied'
            ? 'Новая редакция подтверждена.' : 'Корректировка отклонена.');
    }

    /** @return array{Event, Game, Actor} */
    private function context(Request $request, string $event, int $game): array
    {
        abort_unless(config('features.invitations.event_attendance')
            && config('features.invitations.historical_game_corrections'), 404);
        $parent = Event::query()->whereRouteIdentifier($event)->firstOrFail();
        $record = $parent->games()->findOrFail($game);
        $user = $request->user()?->canonical();
        abort_unless($user !== null && $user->isConfirmed() && ! $user->isBlocked()
            && ! $user->trashed() && ! $user->isAnonymized(), 403);
        $actor = $this->actors->resolve($user, null);
        abort_unless($actor !== null && $this->corrections->canPropose($parent, $record, $actor), 403);

        return [$parent, $record, $actor];
    }

    private function sources(Event $event): \Illuminate\Database\Eloquent\Builder
    {
        return AccountInvitation::query()->where('category', 'user')->where('purpose', 'event_attendance')
            ->where('scope_type', 'event')->where('scope_id', $event->id)
            ->where('status', 'completed')->whereNotNull('accepted_user_id');
    }

    private function back(Event $event, Game $game, string $message): RedirectResponse
    {
        return redirect()->route('events.games.historical-corrections.index', [$event->routeIdentifier(), $game->id])
            ->with('status', $message)->withHeaders(self::HEADERS);
    }
}
