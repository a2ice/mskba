<?php

namespace Tests\Feature\Telegram;

use App\Modules\Contact\Domain\Enums\ContactTypeEnum;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Venue\Domain\Enums\VenueStatusEnum;
use App\Modules\Venue\Domain\Models\Venue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use App\Modules\Telegram\Domain\Models\TelegramAccount;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class NativeTelegramPollMvpTest extends TestCase
{
    use RefreshDatabase;

    public static function participationScenarios(): array
    {
        return [
            'training with linked voter' => ['training', true],
            'game with unknown voter' => ['game', false],
        ];
    }

    #[DataProvider('participationScenarios')]
    public function test_draft_native_poll_publication_vote_revote_and_close(string $type, bool $linked): void
    {
        \Illuminate\Support\Facades\Queue::fake();
        config([
            'telegram.bot_token' => '123456:mvp-test',
            'telegram.bot_username' => 'test_bot',
            'telegram.main_chat_id' => '-100123',
            'telegram.webhook_secret' => 'mvp-secret',
            'telegram.updates_transport' => 'webhook',
            'telegram.api_ip' => null,
            'telegram.http_proxy' => null,
            'features.telegram.poll_provisional_identity' => ! $linked,
        ]);
        \Illuminate\Support\Facades\Http::fake([
            '*/sendMessage' => \Illuminate\Support\Facades\Http::response(['ok' => true, 'result' => ['message_id' => 501]]),
            '*/sendPoll' => \Illuminate\Support\Facades\Http::response(['ok' => true, 'result' => ['message_id' => 502, 'poll' => ['id' => 'mvp-poll']]]),
            '*/editMessageText' => \Illuminate\Support\Facades\Http::response(['ok' => true, 'result' => true]),
            '*/stopPoll' => \Illuminate\Support\Facades\Http::response(['ok' => true, 'result' => ['id' => 'mvp-poll', 'is_closed' => true]]),
        ]);
        $owner = $this->verifiedOrganizer();
        $player = $linked ? $this->verifiedOrganizer() : null;
        if ($player !== null) {
            TelegramAccount::query()->create(['user_id' => $player->id, 'telegram_user_id' => 777]);
        } else {
            $this->assertDatabaseMissing('telegram_accounts', ['telegram_user_id' => 777]);
        }
        $chat = \App\Modules\Telegram\Domain\Models\TelegramChat::query()->create([
            'telegram_chat_id' => -100123, 'title' => 'DEV test', 'type' => 'supergroup',
            'is_active' => true, 'publishes_events' => true, 'publishes_coordination' => false,
        ]);
        $this->actingAs($owner)->postJson(route('events.drafts.store'), [
            'event_request_id' => (string) Str::uuid(), 'type' => $type, 'title' => 'Native poll event',
        ])->assertCreated();
        $draft = Event::query()->sole();
        $this->get(route('events.show', $draft->routeIdentifier()))->assertOk()
            ->assertSee('Карточка + опрос Telegram');
        $settings = [
            'visibility' => 'public', 'discussion_enabled' => true, 'report_comments_enabled' => true,
            'publish_to_telegram' => true, 'telegram_chat_ids' => [$chat->id], 'telegram_publication_mode' => 'card_with_poll',
        ];
        $this->patchJson(route('events.drafts.save', [$draft->routeIdentifier(), 'settings']), $settings)->assertOk();
        $this->assertSame('card_with_poll', $draft->fresh()->draft_telegram_publication_mode);
        $venue = $this->venue();
        $start = now(config('app.timezone'))->addDays(3)->setTime(18, 0)->format('Y-m-d\TH:i');
        $this->postJson(route('events.drafts.publish', $draft->routeIdentifier()), ['sections' => [
            'schedule' => ['venue_id' => $venue->id, 'starts_at' => $start, 'duration_minutes' => 90, 'time_confirmed' => true],
            'participants' => ['max_participants' => 10, 'organizer_participates' => false],
            'pricing' => ['is_paid' => false],
            'settings' => $settings,
        ]])->assertOk();
        $event = $draft->fresh();
        $this->assertSame($type, $event->type->value);
        $publication = $event->telegramPublications()->sole();
        $this->assertSame('card_with_poll', $publication->mode->value);
        $sync = fn () => app()->call([new \App\Modules\Telegram\Infrastructure\Jobs\SyncTelegramEventPublicationJob(
            $event->id, 'change', $publication->id), 'handle']);
        $sync();
        $poll = $publication->polls()->sole();
        $this->assertSame('open', $poll->status);
        $this->assertSame('mvp-poll', $poll->poll_id);
        \Illuminate\Support\Facades\Http::assertSentCount(2);
        $sync();
        \Illuminate\Support\Facades\Http::assertSentCount(2);

        foreach ([[100, [0], 'confirmed'], [101, [2], 'tentative'], [102, [], 'left']] as [$id, $options, $status]) {
            $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'mvp-secret')->postJson(
                route('integrations.telegram.webhook'), ['update_id' => $id, 'poll_answer' => [
                    'poll_id' => 'mvp-poll', 'user' => ['id' => 777, 'is_bot' => false], 'option_ids' => $options,
                ]])->assertOk();
            // Execute the queued handler explicitly; RefreshDatabase wraps this
            // test in a transaction so afterCommit dispatch itself is not E2E here.
            app()->call([new \App\Modules\Telegram\Infrastructure\Jobs\ProcessTelegramPollParticipationJob(
                $event->id, 777), 'handle']);
            $account = TelegramAccount::query()->where('telegram_user_id', 777)->sole();
            $player ??= $account->user;
            $this->assertSame($player->id, $account->user_id);
            if (! $linked) {
                $this->assertSame(UserStatusEnum::UNCONFIRMED, $player->status);
                $this->assertNull($account->last_auth_at);
                $this->assertFalse($player->consents()->exists());
            }
            $this->assertDatabaseHas('event_participants', [
                'event_id' => $event->id, 'user_id' => $player->id, 'status' => $status,
            ]);
            $sync();
        }
        \Illuminate\Support\Facades\Http::assertSent(fn ($request) =>
            str_ends_with($request->url(), '/editMessageText') && str_contains((string) $request['text'], 'Участие (все источники)')
            && str_contains((string) $request['text'], 'Пойду: 1/10'));
        $this->travelTo($event->starts_at->addMinute());
        $sync();
        $this->assertSame('closed', $poll->fresh()->status);
        \Illuminate\Support\Facades\Http::assertSent(fn ($request) => str_ends_with($request->url(), '/stopPoll')
            && $request['message_id'] === 502);
        $this->assertSame(1, $publication->polls()->count());
    }

    public function test_existing_game_publication_lifecycle_requires_scoped_permission_and_preserves_roster(): void
    {
        \Illuminate\Support\Facades\Queue::fake();
        config([
            'telegram.bot_token' => '123456:lifecycle-test',
            'telegram.bot_username' => 'test_bot',
            'telegram.main_chat_id' => '-100123',
            'telegram.webhook_secret' => 'lifecycle-secret',
            'telegram.updates_transport' => 'webhook',
            'telegram.api_ip' => null,
            'telegram.http_proxy' => null,
        ]);
        \Illuminate\Support\Facades\Http::fake([
            '*/sendMessage' => \Illuminate\Support\Facades\Http::sequence()
                ->push(['ok' => true, 'result' => ['message_id' => 501]])
                ->push(['ok' => true, 'result' => ['message_id' => 601]])
                ->push(['ok' => true, 'result' => ['message_id' => 701]]),
            '*/sendPoll' => \Illuminate\Support\Facades\Http::sequence()
                ->push(['ok' => true, 'result' => ['message_id' => 502, 'poll' => ['id' => 'lifecycle-1']]])
                ->push(['ok' => true, 'result' => ['message_id' => 503, 'poll' => ['id' => 'lifecycle-2']]])
                ->push(['ok' => true, 'result' => ['message_id' => 602, 'poll' => ['id' => 'lifecycle-3']]])
                ->push(['ok' => true, 'result' => ['message_id' => 702, 'poll' => ['id' => 'lifecycle-4']]]),
            '*/editMessageText' => \Illuminate\Support\Facades\Http::response(['ok' => true, 'result' => true]),
            '*/stopPoll' => \Illuminate\Support\Facades\Http::response(['ok' => true, 'result' => ['is_closed' => true]]),
            '*/deleteMessage' => \Illuminate\Support\Facades\Http::response(['ok' => true, 'result' => true]),
        ]);
        $owner = $this->verifiedOrganizer();
        $player = $this->verifiedOrganizer();
        TelegramAccount::query()->create(['user_id' => $player->id, 'telegram_user_id' => 777]);
        $chat = \App\Modules\Telegram\Domain\Models\TelegramChat::query()->create([
            'telegram_chat_id' => -100123, 'title' => 'DEV lifecycle', 'type' => 'supergroup',
            'is_active' => true, 'publishes_events' => true, 'publishes_coordination' => false,
        ]);

        // The game was published only on the portal.
        $this->actingAs($owner)->postJson(route('events.drafts.store'), [
            'event_request_id' => (string) Str::uuid(), 'type' => 'game', 'title' => 'Lifecycle game',
        ])->assertCreated();
        $event = Event::query()->sole();
        $venue = $this->venue();
        $start = now(config('app.timezone'))->addDays(3)->setTime(18, 0)->format('Y-m-d\TH:i');
        $this->postJson(route('events.drafts.publish', $event->routeIdentifier()), ['sections' => [
            'schedule' => ['venue_id' => $venue->id, 'starts_at' => $start, 'duration_minutes' => 90, 'time_confirmed' => true],
            'participants' => ['max_participants' => 10, 'organizer_participates' => false],
            'pricing' => ['is_paid' => false],
            'settings' => ['visibility' => 'public', 'discussion_enabled' => true, 'report_comments_enabled' => true],
        ]])->assertOk();
        $event->refresh();
        $this->assertSame(0, $event->telegramPublications()->count());
        $show = route('events.publications.show', $event->routeIdentifier());
        $submit = route('events.publications.update', $event->routeIdentifier());
        $fields = ['telegram_chat_ids' => [$chat->id], 'telegram_publication_mode' => 'card'];

        // An event editor is not automatically a Telegram publisher.
        $contracts = app(\App\Modules\Contract\Application\Services\EntityContractManager::class);
        $scope = \App\Modules\Contract\Domain\Enums\ContractMembershipScopeTypeEnum::EVENT;
        $permission = \App\Modules\Event\Domain\Enums\EventResponsibilityPermissionEnum::class;
        $delegate = $contracts->invite($scope, $event->id, $owner, $player, 'Event editor', [$permission::UPDATE_EVENT->value]);
        $contracts->respond($delegate, $player, true);
        $this->actingAs($player)->get($show)->assertForbidden();
        $this->post($submit, $fields)->assertForbidden();
        $this->assertSame(0, $event->telegramPublications()->count());
        \Illuminate\Support\Facades\Http::assertNothingSent();

        $this->actingAs($owner)->get($show)->assertOk();
        $save = function (array $fields) use ($submit, $show): void {
            $this->post($submit, $fields)->assertRedirect($show)->assertSessionHasNoErrors();
        };
        // One explicit group selection suffices; no master checkbox.
        $save($fields);
        $publication = $event->telegramPublications()->sole();
        $sync = fn () => app()->call([new \App\Modules\Telegram\Infrastructure\Jobs\SyncTelegramEventPublicationJob(
            $event->id, 'change', $publication->id), 'handle']);
        $sync();
        $this->assertSame(501, $publication->fresh()->message_id);
        $this->assertSame(0, $publication->polls()->count());
        $action = function (string $command) use ($save, $publication, $sync): void {
            $save(['telegram_publication_actions' => [$publication->id => $command]]);
            $this->assertSame($command, $publication->fresh()->pending_action);
            $sync();
            $this->assertNull($publication->fresh()->pending_action);
        };
        $action('refresh');
        $this->assertSame(501, $publication->fresh()->message_id);
        $action('add_poll');
        $poll = $publication->polls()->sole();
        $this->assertSame('open', $poll->status);
        $this->assertSame('lifecycle-1', $poll->poll_id);
        $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'lifecycle-secret')->postJson(
            route('integrations.telegram.webhook'), ['update_id' => 100, 'poll_answer' => [
                'poll_id' => 'lifecycle-1', 'user' => ['id' => 777, 'is_bot' => false], 'option_ids' => [0],
            ]])->assertOk();
        app()->call([new \App\Modules\Telegram\Infrastructure\Jobs\ProcessTelegramPollParticipationJob(
            $event->id, 777), 'handle']);
        $participant = $event->participants()->where('user_id', $player->id)->sole();
        $this->assertSame('confirmed', $participant->status->value);

        $action('restart_poll');
        $this->assertSame('closed', $poll->fresh()->status);
        $this->assertSame('lifecycle-2', $publication->polls()->latest('generation')->first()->poll_id);
        $this->assertSame('confirmed', $participant->fresh()->status->value);
        // Old messages cannot withdraw or replace an accepted RSVP.
        $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'lifecycle-secret')->postJson(
            route('integrations.telegram.webhook'), ['update_id' => 101, 'poll_answer' => [
                'poll_id' => 'lifecycle-1', 'user' => ['id' => 777, 'is_bot' => false], 'option_ids' => [],
            ]])->assertOk();
        app()->call([new \App\Modules\Telegram\Infrastructure\Jobs\ProcessTelegramPollParticipationJob(
            $event->id, 777), 'handle']);
        $this->assertSame('confirmed', $participant->fresh()->status->value);

        $action('republish');
        $this->assertSame(601, $publication->fresh()->message_id);
        $this->assertSame('lifecycle-3', $publication->polls()->latest('generation')->first()->poll_id);
        $action('delete');
        $this->assertSame('removed', $publication->fresh()->status);
        $this->assertNull($publication->fresh()->message_id);
        $sent = \Illuminate\Support\Facades\Http::recorded()->count();
        $sync();
        \Illuminate\Support\Facades\Http::assertSentCount($sent);
        $this->assertSame('confirmed', $participant->fresh()->status->value);
        $action('republish');
        $this->assertSame(701, $publication->fresh()->message_id);
        $this->assertSame('lifecycle-4', $publication->polls()->latest('generation')->first()->poll_id);
        $this->assertSame(4, $publication->polls()->count());
        $this->assertSame('confirmed', $participant->fresh()->status->value);
        $sent = \Illuminate\Support\Facades\Http::recorded()->count();
        $sync();
        \Illuminate\Support\Facades\Http::assertSentCount($sent);
    }

    private function verifiedOrganizer(): User
    {
        $user = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
        $user->contacts()->create([
            'type' => ContactTypeEnum::EMAIL,
            'value' => 'event-organizer-'.$user->id.'@example.test',
            'is_primary' => true, 'is_public' => false, 'verified_at' => now(),
        ]);

        return $user;
    }

    private function venue(): Venue
    {
        return Venue::factory()->create([
            'status' => VenueStatusEnum::CONFIRMED, 'is_published' => true,
        ]);
    }
}
