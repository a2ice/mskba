<?php

namespace Tests\Feature\Telegram;

use App\Modules\Event\Domain\Enums\EventTypeEnum;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Identity\Application\Services\UserPrivacyAccessService;
use App\Modules\Identity\Domain\Enums\UserPrivacySettingTypeEnum;
use App\Modules\Identity\Domain\Enums\UserRegistrationChannelEnum;
use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Telegram\Application\DTO\TelegramUserIdentityDTO;
use App\Modules\Telegram\Application\Services\TelegramEventPollTerms;
use App\Modules\Telegram\Application\UseCases\ProvisionTelegramPollIdentity;
use App\Modules\Telegram\Application\UseCases\RecordTelegramPollAnswer;
use App\Modules\Telegram\Application\UseCases\ResolveTelegramUserHandler;
use App\Modules\Telegram\Domain\Enums\TelegramEventPublicationMode;
use App\Modules\Telegram\Domain\Models\TelegramAccount;
use App\Modules\Telegram\Domain\Models\TelegramEventPoll;
use App\Modules\Telegram\Domain\Models\TelegramEventPublication;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

final class ProvisionTelegramPollIdentityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Http::fake();
        config([
            'features.telegram.poll_provisional_identity' => true,
            'telegram.bot_token' => '123456:test',
            'telegram.updates_transport' => 'webhook',
        ]);
    }

    public function test_valid_vote_creates_one_minimal_private_identity_without_authentication(): void
    {
        [$event, $poll] = $this->eventPoll();
        $this->vote($poll, 100, [0]);
        $service = app(ProvisionTelegramPollIdentity::class);
        $user = $service->handle($event->id, 777);
        $this->assertNotNull($user);
        $this->assertSame($user->id, $service->handle($event->id, 777)?->id);
        $this->assertSame(UserStatusEnum::UNCONFIRMED, $user->status);
        $this->assertSame(UserRegistrationChannelEnum::TELEGRAM_CHAT, $user->registration_channel);
        $this->assertMatchesRegularExpression('/^player_[a-z0-9]{16}$/', $user->username);
        $this->assertNull($user->password);
        $this->assertNull($user->first_logged_in_at);
        $this->assertNotNull($user->personal_data_distribution_required_at);
        $this->assertNull($user->personal_data_distribution_setup_completed_at);
        $this->assertFalse($user->contacts()->exists());
        $this->assertFalse($user->consents()->exists());
        $account = TelegramAccount::query()->where('telegram_user_id', 777)->sole();
        $this->assertNull($account->last_auth_at);
        $this->assertNull($account->username);
        $this->assertNull($account->first_name);
        $this->assertNull($account->photo_url);
        $privacy = app(UserPrivacyAccessService::class);
        foreach ([UserPrivacySettingTypeEnum::PROFILE, UserPrivacySettingTypeEnum::AVATAR,
            UserPrivacySettingTypeEnum::PROFILE_AGE, UserPrivacySettingTypeEnum::PROFILE_GENDER,
            UserPrivacySettingTypeEnum::DISCOVERABILITY] as $type) {
            $this->assertFalse($privacy->allows($user, null, $type));
            $this->assertFalse($privacy->allows($user, User::factory()->create(), $type));
        }
        $this->assertGuest();
        Http::assertNothingSent();
    }

    public function test_authenticated_resolver_reuses_the_provisioned_identity(): void
    {
        [$event, $poll] = $this->eventPoll();
        $this->vote($poll, 100, [2]);
        $user = app(ProvisionTelegramPollIdentity::class)->handle($event->id, 777);
        $this->assertNotNull($user);
        $result = app(ResolveTelegramUserHandler::class)->handle(new TelegramUserIdentityDTO(
            id: 777, username: 'test_player', firstName: 'Test', lastName: null,
            languageCode: null, photoUrl: null, rawData: [], source: 'telegram_mini_app',
            registrationChannel: UserRegistrationChannelEnum::TELEGRAM_MINI_APP, authenticated: true,
        ));
        $this->assertFalse($result['created']);
        $this->assertSame($user->id, $result['user']->id);
        $this->assertNotNull($result['telegram_account']->last_auth_at);
        $this->assertNull($user->fresh()->personal_data_distribution_setup_completed_at);
    }

    public function test_disabled_retracted_or_changed_poll_does_not_create_identity(): void
    {
        [$event, $poll] = $this->eventPoll();
        $service = app(ProvisionTelegramPollIdentity::class);
        $this->vote($poll, 100, [0]);
        config(['features.telegram.poll_provisional_identity' => false]);
        $this->assertNull($service->handle($event->id, 777));
        config(['features.telegram.poll_provisional_identity' => true]);
        $this->vote($poll, 101, []);
        $this->assertNull($service->handle($event->id, 777));
        $this->vote($poll, 102, [0]);
        $event->update(['time_comment' => 'Changed']);
        $this->assertNull($service->handle($event->id, 777));
        $this->assertDatabaseMissing('telegram_accounts', ['telegram_user_id' => 777]);
    }

    public function test_removed_provisional_identity_cannot_be_recreated_from_same_vote(): void
    {
        [$event, $poll] = $this->eventPoll();
        $this->vote($poll, 100, [0]);
        $service = app(ProvisionTelegramPollIdentity::class);
        $user = $service->handle($event->id, 777);
        $this->assertNotNull($user);
        TelegramAccount::query()->where('telegram_user_id', 777)->delete();
        $user->delete();
        $this->vote($poll, 101, [2]);
        $this->assertNull($service->handle($event->id, 777));
        $this->assertDatabaseMissing('telegram_accounts', ['telegram_user_id' => 777]);
    }

    public function test_account_deletion_blocks_retained_votes_after_original_poll_is_removed(): void
    {
        [$event, $poll] = $this->eventPoll();
        $this->vote($poll, 100, [0]);
        $service = app(ProvisionTelegramPollIdentity::class);
        $user = $service->handle($event->id, 777);
        $this->assertNotNull($user);

        [$otherEvent, $otherPoll] = $this->eventPoll('other-poll');
        $this->vote($otherPoll, 101, [2]);
        app(\App\Modules\Identity\Application\UseCases\DeleteOwnAccountHandler::class)->handle($user);
        $poll->delete();

        $this->assertNull($service->handle($otherEvent->id, 777));
        $this->assertDatabaseMissing('telegram_accounts', ['telegram_user_id' => 777]);

        // No indefinite identity registry: after all old votes are removed,
        // a genuinely new vote in a new poll is a fresh participation request.
        $otherPoll->delete();
        [$newEvent, $newPoll] = $this->eventPoll('new-poll');
        $this->vote($newPoll, 102, [0]);
        $newUser = $service->handle($newEvent->id, 777);
        $this->assertNotNull($newUser);
        $this->assertNotSame($user->id, $newUser->id);
    }

    public function test_blocked_link_is_not_recreated(): void
    {
        [$event, $poll] = $this->eventPoll();
        $user = User::factory()->create(['status' => UserStatusEnum::BLOCKED]);
        TelegramAccount::query()->create(['user_id' => $user->id, 'telegram_user_id' => 777]);
        $this->vote($poll, 100, [0]);
        $this->assertNull(app(ProvisionTelegramPollIdentity::class)->handle($event->id, 777));
        $this->assertSame($user->id, TelegramAccount::query()->where('telegram_user_id', 777)->sole()->user_id);
    }

    public function test_worker_applies_and_updates_private_provisional_rsvp_without_general_readiness(): void
    {
        [$event, $poll] = $this->eventPoll();
        $this->vote($poll, 100, [0]);
        $job = new \App\Modules\Telegram\Infrastructure\Jobs\ProcessTelegramPollParticipationJob($event->id, 777);
        app()->call([$job, 'handle']);
        $user = TelegramAccount::query()->where('telegram_user_id', 777)->sole()->user;
        $this->assertFalse(app(\App\Modules\Identity\Application\Services\ContextualActionIntents::class)->ready($user));
        $this->assertDatabaseHas('event_participants', ['event_id' => $event->id, 'user_id' => $user->id, 'status' => 'confirmed']);
        $roster = app(\App\Modules\Event\Application\Services\EventPreviewRoster::class)->forEvent($event->fresh(), null);
        $member = collect($roster['members'])->firstWhere('name', 'Участник');
        $this->assertNotNull($member);
        $this->assertNull($member['url']);
        $this->assertNull($member['avatar_url']);
        // The active app can render the compatibility page for scheduled
        // events. Its initial HTML must respect the same private projection.
        $this->get(route('events.show', $event->routeIdentifier()))
            ->assertOk()->assertDontSee($user->username);
        $entry = \App\Modules\Social\Domain\Models\SocialWallEntry::query()->where('actor_user_id', $user->id)
            ->where('kind', 'event_rsvp_changed')->latest('id')->firstOrFail();
        $presented = app(\App\Modules\Social\Application\Services\SocialWallService::class)->present($entry);
        $this->assertSame('Участник', $presented['actor']);
        $this->vote($poll, 101, [2]);
        app()->call([$job, 'handle']);
        $this->assertDatabaseHas('event_participants', ['event_id' => $event->id, 'user_id' => $user->id, 'status' => 'tentative']);
        $this->vote($poll, 102, []);
        app()->call([$job, 'handle']);
        $this->assertDatabaseHas('event_participants', ['event_id' => $event->id, 'user_id' => $user->id, 'status' => 'left']);
        $this->assertSame(1, TelegramAccount::query()->where('telegram_user_id', 777)->count());
        // Completing setup without accepting profile distribution must not
        // retroactively expose the identity in historical timeline entries.
        $user->forceFill(['personal_data_distribution_setup_completed_at' => now()])->save();
        $historical = app(\App\Modules\Social\Application\Services\SocialWallService::class)
            ->latestForEvent($event->fresh())->firstWhere('id', $entry->id);
        $this->assertNotNull($historical);
        $this->assertSame('Участник', app(\App\Modules\Social\Application\Services\SocialWallService::class)->present($historical)['actor']);
        $this->assertGuest();
    }

    public function test_worker_does_not_provision_when_feature_disabled(): void
    {
        [$event, $poll] = $this->eventPoll();
        config(['features.telegram.poll_provisional_identity' => false]);
        $this->vote($poll, 100, [0]);
        app()->call([new \App\Modules\Telegram\Infrastructure\Jobs\ProcessTelegramPollParticipationJob($event->id, 777), 'handle']);
        $this->assertDatabaseMissing('telegram_accounts', ['telegram_user_id' => 777]);
    }

    private function eventPoll(string $pollId = 'test-poll'): array
    {
        $event = Event::factory()->create(['type' => EventTypeEnum::TRAINING, 'time_confirmed' => true, 'is_paid' => false]);
        $publication = TelegramEventPublication::query()->create([
            'event_id' => $event->id, 'chat_id' => '-100123', 'message_id' => 500 + $event->id,
            'mode' => TelegramEventPublicationMode::CARD_WITH_POLL, 'status' => 'published',
        ]);
        $poll = $publication->polls()->create([
            'generation' => 1, 'bot_id' => '123456', 'poll_id' => $pollId, 'message_id' => 501,
            'status' => 'open', 'published_at' => now(), 'terms_hash' => TelegramEventPollTerms::hash($event->fresh()),
        ]);
        return [$event, $poll];
    }

    private function vote(TelegramEventPoll $poll, int $updateId, array $options): void
    {
        app(RecordTelegramPollAnswer::class)->handle([
            'poll_id' => $poll->poll_id, 'user' => ['id' => 777, 'is_bot' => false, 'first_name' => 'Ignored'],
            'option_ids' => $options,
        ], $updateId);
    }
}
