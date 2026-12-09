<?php

namespace Tests\Feature\Telegram;

use App\Modules\Event\Domain\Enums\EventVisibilityEnum;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Telegram\Application\Services\TelegramEventPollIntentions;
use App\Modules\Telegram\Application\UseCases\RecordTelegramPollAnswer;
use App\Modules\Telegram\Domain\Enums\TelegramEventPublicationMode;
use App\Modules\Telegram\Domain\Models\TelegramAccount;
use App\Modules\Telegram\Domain\Models\TelegramEventPoll;
use App\Modules\Telegram\Domain\Models\TelegramEventPublication;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

final class TelegramEventPollIntentionsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Http::fake();
        config([
            'telegram.bot_token' => '123456:intentions-test',
            'telegram.main_chat_id' => '-100123',
            'telegram.updates_transport' => 'webhook',
        ]);
    }

    public function test_same_user_and_linked_alias_in_multiple_groups_count_once(): void
    {
        $event = Event::factory()->create();
        $first = $this->poll($event, '-100123', 'first');
        $second = $this->poll($event, '-100456', 'second');
        $canonical = User::factory()->create();
        $alias = User::factory()->create();
        $alias->forceFill(['canonical_user_id' => $canonical->id])->save();
        $account = $this->account($canonical, 777);
        $this->account($alias, 888);
        $this->vote($first, 777, 100, [0]);
        $this->vote($second, 777, 101, [0]);
        $this->vote($second, 888, 102, [0]);

        $before = DB::table('event_participants')->count();
        $projection = app(TelegramEventPollIntentions::class)->forEvent($event->id);

        $this->assertSame([$canonical->id => 0], $projection['intents']);
        $this->assertSame([], $projection['conflicts']);
        $this->assertSame($before, DB::table('event_participants')->count());
        $this->assertSame('Original', $account->fresh()->first_name);
        $this->assertNull($account->fresh()->last_auth_at);
        Http::assertNothingSent();
    }

    public function test_conflicting_answers_are_not_arbitrarily_resolved_and_retraction_is_local(): void
    {
        $event = Event::factory()->create();
        $first = $this->poll($event, '-100123', 'first');
        $second = $this->poll($event, '-100456', 'second');
        $user = User::factory()->create();
        $this->account($user, 777);
        $this->vote($first, 777, 100, [0]);
        $this->vote($second, 777, 101, [1]);
        $service = app(TelegramEventPollIntentions::class);

        $this->assertSame([$user->id], $service->forEvent($event->id)['conflicts']);
        $this->assertSame([], $service->forEvent($event->id)['intents']);

        $this->vote($second, 777, 102, []);
        $this->assertSame([$user->id => 0], $service->forEvent($event->id)['intents']);
        $this->vote($first, 777, 103, []);
        $this->assertSame([], $service->forEvent($event->id)['intents']);
    }

    public function test_unknown_and_blocked_identities_are_separate_and_no_account_is_created(): void
    {
        $event = Event::factory()->create();
        $first = $this->poll($event, '-100123', 'first');
        $second = $this->poll($event, '-100456', 'second');
        $blocked = User::factory()->create(['status' => UserStatusEnum::BLOCKED]);
        $alias = User::factory()->create();
        $alias->forceFill(['canonical_user_id' => $blocked->id])->save();
        $deleted = User::factory()->create();
        $this->account($alias, 888);
        $this->account($deleted, 999);
        $deleted->delete();
        $before = DB::table('users')->count();

        $this->vote($first, 777, 100, [0]);
        $this->vote($second, 777, 101, [0]);
        $this->vote($first, 888, 102, [0]);
        $this->vote($first, 999, 103, [0]);

        $projection = app(TelegramEventPollIntentions::class)->forEvent($event->id);
        $this->assertSame([], $projection['intents']);
        $this->assertSame([777], $projection['unlinked']);
        $this->assertSame([888, 999], $projection['excluded']);
        $this->assertSame($before, DB::table('users')->count());
    }

    public function test_superseded_closed_and_foreign_bot_polls_are_not_actionable(): void
    {
        $event = Event::factory()->create();
        $old = $this->poll($event, '-100123', 'old');
        $closed = $this->poll($event, '-100456', 'closed');
        $foreign = $this->poll($event, '-100789', 'foreign');
        $user = User::factory()->create();
        $this->account($user, 777);
        $this->vote($old, 777, 100, [0]);
        $this->vote($closed, 777, 101, [0]);
        $this->vote($foreign, 777, 102, [0]);
        $old->publication->polls()->create(['generation' => 2, 'bot_id' => '123456']);
        $closed->update(['status' => 'closed', 'closed_at' => now()]);
        $foreign->update(['bot_id' => '999999']);

        $this->assertSame([], app(TelegramEventPollIntentions::class)->forEvent($event->id)['intents']);
    }

    public function test_projection_rechecks_privacy_and_staging_allowlist(): void
    {
        $event = Event::factory()->create();
        $poll = $this->poll($event, '-100123', 'first');
        $user = User::factory()->create();
        $this->account($user, 777);
        $this->vote($poll, 777, 100, [2]);
        $service = app(TelegramEventPollIntentions::class);
        $this->assertSame([$user->id => 2], $service->forEvent($event->id)['intents']);

        config([
            'app.env' => 'staging', 'app.url' => 'https://dev.mskba.ru',
            'telegram.staging.bot_id' => '123456', 'telegram.staging.allowed_chat_ids' => '-100123',
        ]);
        $this->assertSame([], $service->forEvent($event->id)['intents']);
        config(['telegram.staging.allowed_chat_ids' => '-100123,777']);
        $this->assertSame([$user->id => 2], $service->forEvent($event->id)['intents']);

        $event->forceFill(['visibility' => EventVisibilityEnum::PRIVATE])->save();
        $this->assertSame([], $service->forEvent($event->id)['intents']);
    }

    private function account(User $user, int $telegramId): TelegramAccount
    {
        return TelegramAccount::query()->create([
            'user_id' => $user->id, 'telegram_user_id' => $telegramId, 'first_name' => 'Original',
        ]);
    }

    private function poll(Event $event, string $chatId, string $pollId): TelegramEventPoll
    {
        $publication = TelegramEventPublication::query()->create([
            'event_id' => $event->id, 'chat_id' => $chatId, 'message_id' => 501,
            'mode' => TelegramEventPublicationMode::CARD_WITH_POLL, 'status' => 'published',
        ]);

        return $publication->polls()->create([
            'generation' => 1, 'bot_id' => '123456', 'poll_id' => $pollId,
            'message_id' => 502, 'status' => 'open', 'published_at' => now(),
        ]);
    }

    private function vote(TelegramEventPoll $poll, int $voterId, int $updateId, array $options): void
    {
        app(RecordTelegramPollAnswer::class)->handle([
            'poll_id' => $poll->poll_id, 'user' => ['id' => $voterId, 'is_bot' => false],
            'option_ids' => $options,
        ], $updateId);
    }
}
