<?php

namespace App\Modules\Telegram\Application\UseCases;

use App\Modules\Contact\Domain\Enums\ContactTypeEnum;
use App\Modules\Contact\Domain\Models\Contact;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Identity\Application\Services\UsernameSuggestionService;
use App\Modules\Identity\Domain\Enums\UserRegistrationChannelEnum;
use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Enums\UserSystemRoleEnum;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Telegram\Application\Services\TelegramEventPollIntentions;
use App\Modules\Telegram\Application\Services\TelegramEventPollTerms;
use App\Modules\Telegram\Application\Services\TelegramPollVoterIdentity;
use App\Modules\Telegram\Domain\Models\TelegramAccount;
use App\Modules\Telegram\Domain\Models\TelegramEventPoll;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Internal provisioning from a current durable poll vote (#1388).
 * Signed poll receipts are evidence of an intention, not authentication.
 * Do not call the ordinary authenticated resolver or grant a contact here.
 */
final readonly class ProvisionTelegramPollIdentity
{
    public function __construct(
        private TelegramPollVoterIdentity $identities,
        private TelegramEventPollIntentions $intentions,
        private ApplyInitialTelegramPollParticipation $participation,
        private UsernameSuggestionService $usernames,
    ) {}

    public function handle(int $eventId, int $telegramUserId): ?User
    {
        if (! config('features.telegram.poll_provisional_identity') || $telegramUserId <= 0) {
            return null;
        }

        // Same lock namespace as signed login and contact linking.
        return Cache::lock("telegram:user:{$telegramUserId}", 15)->block(5,
            fn (): ?User => DB::transaction(fn (): ?User => $this->provision($eventId, $telegramUserId), 3),
        );
    }

    private function provision(int $eventId, int $telegramUserId): ?User
    {
        $account = TelegramAccount::query()->where('telegram_user_id', $telegramUserId)->lockForUpdate()->first();
        if ($account !== null) {
            return $this->identities->resolve($account)['user'];
        }

        // An existing contact with no account can mean a detached/deleted
        // identity or an incomplete link. Never guess its owner from a vote.
        if (Contact::query()->withTrashed()->where('type', ContactTypeEnum::TELEGRAM->value)
            ->where('value', (string) $telegramUserId)->exists()) {
            return null;
        }

        $event = Event::query()->lockForUpdate()->find($eventId);
        if ($event === null || ! $this->participation->eligible($event)) {
            return null;
        }

        // Receipts serialize per poll. Lock the event's poll rows before
        // re-reading the live projection, rather than trusting a queued choice.
        TelegramEventPoll::query()->whereHas('publication', fn ($query) => $query->where('event_id', $eventId))
            ->orderBy('id')->lockForUpdate()->get(['id']);
        $projection = $this->intentions->forEvent($eventId, TelegramEventPollTerms::hash($event));
        if (! in_array($telegramUserId, $projection['unlinked'], true)) {
            return null;
        }

        // A prior provisioning marker anywhere in retained votes prevents
        // automatic recreation after detachment, even in a different event.
        // Explicit authenticated registration still uses the normal resolver.
        if (DB::table('telegram_poll_identity_provisions as provisions')
            ->join('telegram_event_poll_votes as votes', 'votes.id', '=', 'provisions.vote_id')
            ->where('votes.telegram_user_id', $telegramUserId)->exists()) {
            return null;
        }
        $votes = DB::table('telegram_event_poll_votes as votes')
            ->join('telegram_event_polls as polls', 'polls.id', '=', 'votes.event_poll_id')
            ->join('telegram_event_publications as publications', 'publications.id', '=', 'polls.publication_id')
            ->where('publications.event_id', $eventId)
            ->where('votes.telegram_user_id', $telegramUserId)
            ->pluck('votes.id');
        if ($votes->isEmpty()) {
            return null;
        }

        do {
            $username = 'player_'.Str::lower(Str::random(16));
        } while (! $this->usernames->isAvailable($username));

        $user = User::query()->create([
            'username' => $username,
            'password' => null,
            'registration_channel' => UserRegistrationChannelEnum::TELEGRAM_CHAT,
            'system_role' => UserSystemRoleEnum::USER,
            'status' => UserStatusEnum::UNCONFIRMED,
            'personal_data_distribution_required_at' => now(),
        ]);
        $user->createProfile([]);
        TelegramAccount::query()->create([
            'user_id' => $user->id,
            'telegram_user_id' => $telegramUserId,
            'raw_data' => ['source' => 'telegram_poll', 'provisional_poll_identity' => true],
        ]);
        DB::table('telegram_poll_identity_provisions')->insert($votes->map(fn ($id) => [
            'vote_id' => $id,
            'created_at' => now(),
        ])->all());

        return $user;
    }
}
