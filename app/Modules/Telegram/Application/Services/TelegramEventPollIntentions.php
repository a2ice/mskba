<?php

namespace App\Modules\Telegram\Application\Services;

use App\Modules\Event\Domain\Enums\EventStatusEnum;
use App\Modules\Event\Domain\Enums\EventVisibilityEnum;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Telegram\Domain\Enums\TelegramEventPublicationMode;
use App\Modules\Telegram\Domain\Models\TelegramAccount;
use App\Modules\Telegram\Infrastructure\Services\TelegramStagingGuard;
use Illuminate\Support\Facades\DB;

/**
 * Internal intention projection, never a public roster or an RSVP writer.
 * Per-poll ordering is already applied by RecordTelegramPollAnswer.
 */
final readonly class TelegramEventPollIntentions
{
    public function __construct(private TelegramPollVoterIdentity $identities) {}

    /**
     * @return array{intents: array<int, int>, conflicts: list<int>, unlinked: list<int>, excluded: list<int>, evidence: array<int, list<int>>, retracted: array<int, list<int>>}
     */
    public function forEvent(int $eventId, ?string $termsHash = null): array
    {
        $result = ['intents' => [], 'conflicts' => [], 'unlinked' => [], 'excluded' => [],
            'evidence' => [], 'retracted' => []];
        $event = Event::query()->find($eventId);
        $botId = explode(':', (string) config('telegram.bot_token'), 2)[0];

        if ($event === null || $event->visibility !== EventVisibilityEnum::PUBLIC
            || $event->status !== EventStatusEnum::PUBLISHED || ($event->getAttributes()['closed_at'] ?? null) !== null
            || $event->ends_at === null
            || ! $event->ends_at->isFuture() || preg_match('/\A[1-9][0-9]*\z/', $botId) !== 1) {
            return $result;
        }

        // A superseded poll is not actionable even if its remote stop failed.
        $votes = DB::table('telegram_event_poll_votes as votes')
            ->join('telegram_event_polls as polls', 'polls.id', '=', 'votes.event_poll_id')
            ->join('telegram_event_publications as publications', 'publications.id', '=', 'polls.publication_id')
            ->where('publications.event_id', $eventId)
            ->where('publications.mode', TelegramEventPublicationMode::CARD_WITH_POLL->value)
            ->where('publications.status', 'published')
            ->where(fn ($query) => $query->whereNull('publications.pending_action')
                ->orWhereNotIn('publications.pending_action', ['delete', 'republish', 'restart_poll']))
            ->whereNotNull('publications.message_id')
            ->where('polls.bot_id', $botId)
            ->where('polls.status', 'open')
            ->whereNull('polls.closed_at')
            ->whereNotNull('polls.poll_id')
            ->whereNotNull('polls.message_id')
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')->from('telegram_event_polls as newer')
                    ->whereColumn('newer.publication_id', 'polls.publication_id')
                    ->whereColumn('newer.generation', '>', 'polls.generation');
            })
            ->when($termsHash !== null, fn ($query) => $query->where('polls.terms_hash', $termsHash))
            ->where(fn ($query) => $query->whereIn('votes.option_index', [0, 1, 2])->orWhereNull('votes.option_index'))
            ->get(['votes.id', 'votes.telegram_user_id', 'votes.option_index', 'publications.chat_id']);

        $votes = $votes->filter(fn ($vote): bool =>
            TelegramStagingGuard::allowsPollTarget($vote->chat_id, (int) $vote->telegram_user_id));
        $accounts = TelegramAccount::query()->with('user')
            ->whereIn('telegram_user_id', $votes->pluck('telegram_user_id')->unique()->all())
            ->get()->keyBy('telegram_user_id');
        $choices = [];
        $unlinked = [];
        $excluded = [];
        $resolved = [];

        foreach ($votes as $vote) {
            $id = (int) $vote->telegram_user_id;
            $identity = $resolved[$id] ??= $this->identities->resolve($accounts->get($id));
            if ($identity['state'] === 'unlinked') {
                if ($vote->option_index === null) {
                    continue;
                }
                $unlinked[$id] = true;

                continue;
            }

            if ($identity['state'] === 'excluded') {
                if ($vote->option_index === null) {
                    continue;
                }
                $excluded[$id] = true;

                continue;
            }

            $canonicalId = (int) $identity['user']->id;
            if ($vote->option_index === null) {
                $result['retracted'][$canonicalId][] = (int) $vote->id;

                continue;
            }
            $choices[$canonicalId][(int) $vote->option_index] = true;
            $result['evidence'][$canonicalId][] = (int) $vote->id;
        }

        foreach ($choices as $canonicalId => $options) {
            if (count($options) === 1) {
                $result['intents'][$canonicalId] = (int) array_key_first($options);
            } else {
                // Receipt timestamps are delivery times, not Telegram vote times.
                // Do not guess which conflicting cross-chat choice is the latest.
                $result['conflicts'][] = $canonicalId;
            }
        }

        ksort($result['intents'], SORT_NUMERIC);
        sort($result['conflicts'], SORT_NUMERIC);
        $result['unlinked'] = array_map('intval', array_keys($unlinked));
        $result['excluded'] = array_map('intval', array_keys($excluded));
        sort($result['unlinked'], SORT_NUMERIC);
        sort($result['excluded'], SORT_NUMERIC);

        return $result;
    }
}
