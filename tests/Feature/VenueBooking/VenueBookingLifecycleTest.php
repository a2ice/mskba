<?php

namespace Tests\Feature\VenueBooking;

use App\Modules\Contract\Domain\Enums\ContractFamilyEnum;
use App\Modules\Contact\Domain\Enums\ContactTypeEnum;
use App\Modules\Contact\Domain\Models\Contact;
use App\Modules\Contract\Domain\Enums\ContractMembershipScopeTypeEnum;
use App\Modules\Contract\Domain\Enums\ContractStatusEnum;
use App\Modules\Contract\Domain\Enums\VenueMembershipAccessLevelEnum;
use App\Modules\Contract\Domain\Models\Contract;
use App\Modules\Contract\Application\Services\EntityContractManager;
use App\Modules\Event\Domain\Enums\VenueBookingScopeEnum;
use App\Modules\Event\Domain\Enums\VenueBookingStatusEnum;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Event\Domain\Models\VenueBooking as LegacyVenueBooking;
use App\Modules\Identity\Application\Services\CurrentActorResolver;
use App\Modules\Identity\Domain\Enums\UserParticipationRoleAssignerEnum;
use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Enums\UserSystemRoleEnum;
use App\Modules\Identity\Domain\Models\Actor;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Venue\Domain\Enums\VenueOperationalStatusEnum;
use App\Modules\Venue\Domain\Enums\VenuePermissionEnum;
use App\Modules\Venue\Domain\Enums\VenueStatusEnum;
use App\Modules\Venue\Domain\Models\Venue;
use App\Modules\Venue\Application\Services\VenueMembershipAccess;
use App\Modules\VenueBooking\Application\Services\VenueBookingActionState;
use App\Modules\VenueBooking\Application\Queries\GetBookingDetails;
use App\Modules\Notification\Domain\Enums\UserNotificationSourceEnum;
use App\Modules\Notification\Domain\Models\UserNotification;
use App\Modules\Notification\Infrastructure\Jobs\SendUserNotificationEmailJob;
use App\Modules\Notification\Presentation\Mail\UserNotificationMail;
use App\Modules\VenueBooking\Application\Services\VenueBookingEventConsumer;
use App\Modules\VenueBooking\Application\Services\VenueBookingOutboxDispatcher;
use App\Modules\VenueBooking\Application\UseCases\AcceptVenueBookingHandler;
use App\Modules\VenueBooking\Application\UseCases\CancelVenueBookingHandler;
use App\Modules\VenueBooking\Application\UseCases\ConfirmVenueBookingHandler;
use App\Modules\VenueBooking\Application\UseCases\ExpireVenueBookingHandler;
use App\Modules\VenueBooking\Application\UseCases\PublishVenueBookingPolicyHandler;
use App\Modules\VenueBooking\Application\UseCases\QuoteVenueBookingHandler;
use App\Modules\VenueBooking\Application\UseCases\RejectVenueBookingHandler;
use App\Modules\VenueBooking\Application\UseCases\RequestVenueBookingHandler;
use App\Modules\VenueBooking\Domain\Events\VenueBookingHeld;
use App\Modules\VenueBooking\Domain\Events\VenueBookingRequested;
use App\Modules\VenueBooking\Domain\Exceptions\VenueBookingIdempotencyException;
use App\Modules\VenueBooking\Domain\Exceptions\VenueBookingTransitionException;
use App\Modules\VenueBooking\Domain\Models\VenueBooking;
use App\Modules\VenueBooking\Domain\Models\VenueBookingOutboxMessage;
use App\Presentation\Theming\ThemeResolver;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event as EventFacade;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\View;
use LogicException;
use RuntimeException;
use Tests\TestCase;

final class VenueBookingLifecycleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('features.venue_rental.rental_flow', true);
        Cache::forget('metrics:venue_booking:conflicts');
        Carbon::setTestNow(CarbonImmutable::parse('2026-08-25 10:00:00', 'Europe/Moscow'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_new_booking_stages_adjacent_conversations_once_without_granting_legacy_access(): void
    {
        [$owner, $ownerActor, $venue] = $this->ownedVenue();
        [$customer, $actor] = $this->userAndActor();
        $admin = User::factory()->withVerifiedContact()->create([
            'status' => UserStatusEnum::CONFIRMED, 'system_role' => UserSystemRoleEnum::SUPERADMIN,
        ]);
        $manager = User::factory()->withVerifiedContact()->create([
            'status' => UserStatusEnum::CONFIRMED, 'system_role' => UserSystemRoleEnum::MANAGER,
        ]);
        app(\App\Modules\Venue\Application\Services\VenueAssignedManagerService::class)->assign($venue, $manager, $admin);
        $quote = $this->quote($venue, $owner, $customer, false);
        $handler = app(RequestVenueBookingHandler::class);
        $booking = $handler->handle($actor, $quote);
        $this->assertSame($booking->id, $handler->handle($actor, $quote)->id);

        $chains = app(\App\Modules\VenueBooking\Application\Services\RentalConversationChains::class);
        $chain = $chains->forBooking($booking);
        $this->assertNotNull($chain);
        $this->assertTrue($chain->ready);
        $this->assertSame([
            ['role' => 'customer', 'user_ids' => [$customer->id]],
            ['role' => 'portal', 'user_ids' => [$manager->id]],
            ['role' => 'venue', 'user_ids' => [$owner->id]],
        ], $chain->nodes);
        $this->assertSame(['customer', 'portal'], $chain->edges->pluck('from_role')->all());
        $this->assertSame(['portal', 'venue'], $chain->edges->pluck('to_role')->all());
        $this->assertArrayNotHasKey('nodes', $chain->toArray());
        $this->assertDatabaseCount('rental_conversation_chains', 1);
        $this->assertDatabaseCount('rental_conversation_edges', 2);
    }

    public function test_private_rental_edges_isolate_messages_and_recheck_permissions(): void
    {
        [$owner, $ownerActor, $venue] = $this->ownedVenue();
        [$customer, $actor] = $this->userAndActor();
        [, $strangerActor] = $this->userAndActor();
        $admin = User::factory()->withVerifiedContact()->create([
            'status' => UserStatusEnum::CONFIRMED, 'system_role' => UserSystemRoleEnum::SUPERADMIN,
        ]);
        $manager = User::factory()->withVerifiedContact()->create([
            'status' => UserStatusEnum::CONFIRMED, 'system_role' => UserSystemRoleEnum::MANAGER,
        ]);
        $managerActor = app(CurrentActorResolver::class)->resolve($manager, null);
        $adminActor = app(CurrentActorResolver::class)->resolve($admin, null);
        $managers = app(\App\Modules\Venue\Application\Services\VenueAssignedManagerService::class);
        $assignment = $managers->assign($venue, $manager, $admin);
        $booking = $this->request($venue, $owner, $customer, $actor, false);
        $chain = app(\App\Modules\VenueBooking\Application\Services\RentalConversationChains::class)->forBooking($booking);
        [$incoming, $outgoing] = $chain->edges->all();
        $messages = app(\App\Modules\VenueBooking\Application\Services\RentalConversationMessages::class);
        $access = app(\App\Modules\VenueBooking\Application\Services\RentalConversationAccess::class);
        $key = (string) \Illuminate\Support\Str::uuid();

        $first = $messages->send($incoming, $actor, $key, 'Личное сообщение заказчика.');
        $this->assertSame($first->id, $messages->send($incoming, $actor, $key, 'Личное сообщение заказчика.')->id);
        $this->assertSame([$first->id], $messages->recent($incoming, $managerActor)->pluck('id')->all());
        $this->assertCount(0, $messages->recent($outgoing, $managerActor));
        $second = $messages->send($outgoing, $managerActor, $key, 'Сообщение для площадки.');
        $this->assertSame([$second->id], $messages->recent($outgoing, $ownerActor)->pluck('id')->all());
        $this->assertSame([$first->id], $messages->recent($incoming, $actor)->pluck('id')->all());

        $expect = function (string $code, callable $call): void {
            try {
                $call();
                $this->fail('A private conversation command must be rejected.');
            } catch (VenueBookingTransitionException $exception) {
                $this->assertSame($code, $exception->errorCode);
            }
        };
        $expect('RENTAL_MESSAGE_CONFLICT', fn () => $messages->send($incoming, $actor, $key, 'Другой текст.'));
        $expect('RENTAL_CONVERSATION_FORBIDDEN', fn () => $messages->recent($outgoing, $actor));
        $expect('RENTAL_CONVERSATION_FORBIDDEN', fn () => $messages->recent($incoming, $ownerActor));
        $expect('RENTAL_CONVERSATION_FORBIDDEN', fn () => $messages->recent($incoming, $strangerActor));
        $expect('RENTAL_CONVERSATION_FORBIDDEN', fn () => $messages->recent($incoming, $adminActor));
        $expect('RENTAL_CONVERSATION_FORBIDDEN', fn () => $messages->send($outgoing, $actor, $key, 'Недопустимый доступ.'));
        $this->assertDatabaseCount('rental_conversation_messages', 2);

        $managers->revoke($venue, $assignment, $admin);
        $this->assertNull($access->side($incoming, $manager));
        $expect('RENTAL_CONVERSATION_FORBIDDEN', fn () => $messages->recent($incoming, $managerActor));
        $expect('RENTAL_CONVERSATION_FORBIDDEN', fn () => $messages->recent($incoming, $adminActor));
        $expect('RENTAL_CONVERSATION_UNAVAILABLE', fn () => $messages->send(
            $incoming, $actor, (string) \Illuminate\Support\Str::uuid(), 'Новый вопрос.',
        ));
        $this->assertSame([$first->id], $messages->recent($incoming, $actor)->pluck('id')->all());
        $this->assertDatabaseCount('rental_conversation_messages', 2);
    }

    public function test_disabling_commissions_preserves_existing_agent_conversation_access(): void
    {
        [$owner, $ownerActor, $venue] = $this->ownedVenue();
        [$customer, $actor] = $this->userAndActor();
        [$agent, $agentActor] = $this->userAndActor();
        $admin = User::factory()->withVerifiedContact()->create([
            'status' => UserStatusEnum::CONFIRMED, 'system_role' => UserSystemRoleEnum::SUPERADMIN,
        ]);
        $manager = User::factory()->withVerifiedContact()->create([
            'status' => UserStatusEnum::CONFIRMED, 'system_role' => UserSystemRoleEnum::MANAGER,
        ]);
        app(\App\Modules\Venue\Application\Services\VenueAssignedManagerService::class)->assign($venue, $manager, $admin);
        $agreements = app(\App\Modules\Venue\Application\Services\VenueAgentAgreementService::class);
        $agreement = $agreements->propose($venue, $agent, $admin, 'percent', '5',
            [VenuePermissionEnum::VIEW_BOOKING_REQUESTS], 'Согласованные условия сотрудничества.');
        $agreement = $agreements->accept($venue, $agreement, $agent, $agreement->terms_hash);
        $agreement = $agreements->verify($venue, $agreement, $admin, 'Договор №123', 'Проверены условия сотрудничества.');
        $agreement = $agreements->activate($venue, $agreement, $admin);
        config()->set('features.venue_rental.conversations', true);
        config()->set('features.venue_rental.private_conversations', true);

        $booking = $this->request($venue, $owner, $customer, $actor, false);
        $chain = app(\App\Modules\VenueBooking\Application\Services\RentalConversationChains::class)->forBooking($booking);
        $incoming = $chain->edges->firstOrFail(fn ($edge) => $edge->from_role === 'customer' && $edge->to_role === 'agent');
        $access = app(\App\Modules\VenueBooking\Application\Services\RentalConversationAccess::class);
        $messages = app(\App\Modules\VenueBooking\Application\Services\RentalConversationMessages::class);
        $first = $messages->send($incoming, $actor, (string) \Illuminate\Support\Str::uuid(), 'Вопрос до отключения комиссий.');

        $commission = app(\App\Modules\VenueBooking\Application\Services\VenueCommissionManager::class);
        $policy = $commission->setVenue($venue, $admin, 'inherit', '0', $agreement->commission_agent_id, true);
        $this->assertTrue($policy->disable_all_commissions);
        $this->assertSame('active', $agreement->fresh()->status);
        $this->assertSame(['from' => [$customer->id], 'to' => [$agent->id]], $access->currentParticipants($incoming));
        $this->assertSame([$first->id], $messages->recent($incoming, $agentActor)->pluck('id')->all());
        $reply = $messages->send($incoming, $agentActor, (string) \Illuminate\Support\Str::uuid(), 'Ответ после отключения комиссий.');
        $next = $messages->send($incoming, $actor, (string) \Illuminate\Support\Str::uuid(), 'Следующий вопрос заказчика.');
        $this->assertSame([$first->id, $reply->id, $next->id], $messages->recent($incoming, $actor)->pluck('id')->all());
        $this->assertNull($access->side($incoming, $owner));
        $this->assertNull($access->side($incoming, $manager));

        $routing = app(\App\Modules\VenueBooking\Application\Services\RentalConversationRouting::class);
        $this->assertSame($chain->nodes, $routing->plan($venue, $venue->primaryCourt()->firstOrFail(), $customer)['nodes']);
        $commission->setVenue($venue, $admin, 'inherit', '0', $agreement->commission_agent_id, false);
        $this->assertSame('to', $access->side($incoming, $agent));
    }

    public function test_private_rental_http_api_is_scoped_and_read_markers_are_individual(): void
    {
        [$owner, $ownerActor, $venue] = $this->ownedVenue();
        [$customer, $actor] = $this->userAndActor();
        [$stranger] = $this->userAndActor();
        $admin = User::factory()->withVerifiedContact()->create([
            'status' => UserStatusEnum::CONFIRMED, 'system_role' => UserSystemRoleEnum::SUPERADMIN,
        ]);
        $manager = User::factory()->withVerifiedContact()->create([
            'status' => UserStatusEnum::CONFIRMED, 'system_role' => UserSystemRoleEnum::MANAGER,
        ]);
        $managers = app(\App\Modules\Venue\Application\Services\VenueAssignedManagerService::class);
        $assignment = $managers->assign($venue, $manager, $admin);
        $booking = $this->request($venue, $owner, $customer, $actor, false);
        $chain = app(\App\Modules\VenueBooking\Application\Services\RentalConversationChains::class)->forBooking($booking);
        [$incoming, $outgoing] = $chain->edges->all();
        $index = fn ($edge) => route('account.rental-conversations.index', $edge);
        $store = fn ($edge) => route('account.rental-conversations.store', $edge);
        $read = fn ($edge) => route('account.rental-conversations.read', $edge);

        config()->set('features.venue_rental.conversations', true);
        $this->actingAs($customer)->getJson($index($incoming))->assertNotFound();
        config()->set('features.venue_rental.private_conversations', true);
        $this->getJson($index($outgoing))->assertForbidden();
        $payload = ['client_id' => (string) \Illuminate\Support\Str::uuid(), 'body' => 'Личный вопрос заказчика.'];
        $first = $this->postJson($store($incoming), $payload)->assertCreated()->assertJsonPath('is_own', true)->json('message_id');
        $this->postJson($store($incoming), $payload)->assertCreated()->assertJsonPath('message_id', $first);
        $this->getJson($index($incoming))->assertOk()->assertJsonPath('unread_count', 0);
        $this->actingAs($manager)->getJson($index($incoming))->assertOk()
            ->assertJsonPath('unread_count', 1)->assertJsonPath('messages.0.client_id', null)
            ->assertJsonPath('messages.0.is_own', false)->assertJsonPath('other_role', 'customer');
        $second = $this->postJson($store($outgoing), [
            'client_id' => (string) \Illuminate\Support\Str::uuid(), 'body' => 'Сообщение площадке.',
        ])->assertCreated()->json('message_id');
        $this->postJson($read($incoming), ['message_id' => $second])->assertNotFound();
        $this->assertDatabaseCount('rental_conversation_reads', 0);
        $this->postJson($read($incoming), ['message_id' => $first])->assertOk()
            ->assertJsonPath('unread_count', 0)->assertJsonPath('last_read_message_id', $first);
        $this->actingAs($owner)->getJson($index($outgoing))->assertOk()->assertJsonPath('unread_count', 1);
        $this->getJson($index($incoming))->assertForbidden();
        $this->actingAs($stranger)->getJson($index($incoming))->assertForbidden();
        $this->actingAs($admin)->getJson($index($incoming))->assertForbidden();
        $this->actingAs($customer)->getJson($index($incoming))->assertOk()->assertJsonPath('last_read_message_id', null);
        $managers->revoke($venue, $assignment, $admin);
        $this->actingAs($manager)->getJson($index($incoming))->assertForbidden();
        $this->assertDatabaseCount('rental_conversation_messages', 2);
    }

    public function test_private_rental_cards_group_only_visible_edges_and_use_protected_page(): void
    {
        [$owner, $ownerActor, $venue] = $this->ownedVenue();
        [$customer, $actor] = $this->userAndActor();
        $admin = User::factory()->withVerifiedContact()->create([
            'status' => UserStatusEnum::CONFIRMED, 'system_role' => UserSystemRoleEnum::SUPERADMIN,
        ]);
        $manager = User::factory()->withVerifiedContact()->create([
            'status' => UserStatusEnum::CONFIRMED, 'system_role' => UserSystemRoleEnum::MANAGER,
        ]);
        app(\App\Modules\Venue\Application\Services\VenueAssignedManagerService::class)->assign($venue, $manager, $admin);
        $managerActor = app(CurrentActorResolver::class)->resolve($manager, null);
        $booking = $this->request($venue, $owner, $customer, $actor, false);
        $chain = app(\App\Modules\VenueBooking\Application\Services\RentalConversationChains::class)->forBooking($booking);
        [$incoming, $outgoing] = $chain->edges->all();
        config()->set('features.venue_rental.conversations', true);
        config()->set('features.venue_rental.private_conversations', true);
        $messages = app(\App\Modules\VenueBooking\Application\Services\RentalConversationMessages::class);
        $messages->send($incoming, $actor, (string) \Illuminate\Support\Str::uuid(), 'Личный вопрос заказчика.');
        $messages->send($outgoing, $managerActor, (string) \Illuminate\Support\Str::uuid(), 'Сообщение площадке.');
        $cards = app(\App\Modules\VenueBooking\Application\Services\RentalConversationCards::class);
        $presenter = app(\App\Modules\Notification\Presentation\Presenters\ConversationGroupPresenter::class);
        $customerCards = $cards->handle($customer, $actor);
        $this->assertCount(1, $customerCards);
        $this->assertFalse($presenter->rentalBlocks($customerCards)->first()['nested']);
        $managerCards = $cards->handle($manager, $managerActor);
        $this->assertCount(2, $managerCards);
        $block = $presenter->rentalBlocks($managerCards)->sole();
        $this->assertTrue($block['nested']);
        $this->assertSame(1, $block['unread_count']);
        $this->assertSame($chain->public_id, $block['key']);
        $this->assertSame(['Сообщение площадке.'], $cards->handle($owner, $ownerActor)->pluck('preview')->all());

        $this->actingAs($customer)->get(route('account.rental-conversations.show', $outgoing))->assertForbidden();
        $this->get(route('account.rental-conversations.show', $incoming))->assertOk()
            ->assertSee('Личный вопрос заказчика.')->assertDontSee('Сообщение площадке.');
        $this->post(route('account.rental-conversations.store', $incoming), [
            'client_id' => (string) \Illuminate\Support\Str::uuid(), 'body' => 'Повторный вопрос.',
        ])->assertRedirect(route('account.rental-conversations.show', $incoming));
        $this->assertDatabaseCount('rental_conversation_messages', 3);
    }

    public function test_private_rental_broadcasts_are_personal_and_recheck_revoked_access(): void
    {
        [$owner, $ownerActor, $venue] = $this->ownedVenue();
        [$customer, $actor] = $this->userAndActor();
        $admin = User::factory()->withVerifiedContact()->create([
            'status' => UserStatusEnum::CONFIRMED, 'system_role' => UserSystemRoleEnum::SUPERADMIN,
        ]);
        $manager = User::factory()->withVerifiedContact()->create([
            'status' => UserStatusEnum::CONFIRMED, 'system_role' => UserSystemRoleEnum::MANAGER,
        ]);
        $managers = app(\App\Modules\Venue\Application\Services\VenueAssignedManagerService::class);
        $assignment = $managers->assign($venue, $manager, $admin);
        $booking = $this->request($venue, $owner, $customer, $actor, false);
        $chain = app(\App\Modules\VenueBooking\Application\Services\RentalConversationChains::class)->forBooking($booking);
        [$incoming, $outgoing] = $chain->edges->all();
        $channel = app(\App\Modules\VenueBooking\Infrastructure\Broadcasting\RentalConversationEdgeChannel::class);
        $access = app(\App\Modules\VenueBooking\Application\Services\RentalConversationAccess::class);
        config()->set('features.venue_rental.conversations', true);
        $this->assertFalse($channel->join($customer, $incoming->public_id, (string) $customer->id));
        config()->set('features.venue_rental.private_conversations', true);
        $this->assertTrue($channel->join($customer, $incoming->public_id, (string) $customer->id));
        $this->assertTrue($channel->join($manager, $incoming->public_id, (string) $manager->id));
        $this->assertFalse($channel->join($customer, $incoming->public_id, (string) $manager->id));
        $this->assertFalse($channel->join($owner, $incoming->public_id, (string) $owner->id));
        $this->assertFalse($channel->join($admin, $incoming->public_id, (string) $admin->id));
        $this->assertFalse($channel->join($customer, $outgoing->public_id, (string) $customer->id));

        $type = \App\Modules\VenueBooking\Infrastructure\Broadcasting\RentalConversationChangedBroadcast::class;
        \Illuminate\Support\Facades\Event::fake([$type]);
        $job = new \App\Modules\VenueBooking\Infrastructure\Jobs\PublishRentalConversationChange($incoming->id);
        $job->handle($access);
        \Illuminate\Support\Facades\Event::assertDispatchedTimes($type, 2);
        \Illuminate\Support\Facades\Event::assertDispatched($type, fn ($event) =>
            $event->userId === $customer->id
            && $event->broadcastWith() === ['changed' => true]
            && $event->broadcastOn()[0]->name === 'private-rental-conversations.'.$incoming->public_id.'.'.$customer->id);
        \Illuminate\Support\Facades\Event::assertNotDispatched($type, fn ($event) => $event->userId === $owner->id);

        \Illuminate\Support\Facades\Event::fake([$type]);
        $readerJob = new \App\Modules\VenueBooking\Infrastructure\Jobs\PublishRentalConversationChange($incoming->id, $manager->id);
        $readerJob->handle($access);
        \Illuminate\Support\Facades\Event::assertDispatchedTimes($type, 1);
        \Illuminate\Support\Facades\Event::assertDispatched($type, fn ($event) => $event->userId === $manager->id);

        $managers->revoke($venue, $assignment, $admin);
        $this->assertFalse($channel->join($manager, $incoming->public_id, (string) $manager->id));
        \Illuminate\Support\Facades\Event::fake([$type]);
        $job->handle($access);
        \Illuminate\Support\Facades\Event::assertDispatchedTimes($type, 1);
        \Illuminate\Support\Facades\Event::assertNotDispatched($type, fn ($event) => $event->userId === $manager->id);
    }

    public function test_customer_cancellation_assessment_is_read_only_and_requires_agreement_for_confirmed_rental(): void
    {
        [$owner, $ownerActor, $venue] = $this->ownedVenue();
        [$applicant, $applicantActor] = $this->userAndActor();
        [, $strangerActor] = $this->userAndActor();
        $booking = $this->request($venue, $owner, $applicant, $applicantActor, false);
        $assessment = app(\App\Modules\VenueBooking\Application\Services\RentalCancellationAssessment::class);

        $this->assertSame('withdraw', $assessment->handle($booking->id, $applicantActor)['mode']);
        $this->assertSame(1, $booking->transitions()->count());
        app(AcceptVenueBookingHandler::class)->handle($booking->id, $ownerActor, 1);
        $this->assertSame('withdraw', $assessment->handle($booking->id, $applicantActor, 2)['mode']);
        $this->assertSame('BOOKING_VERSION_CONFLICT', $assessment->handle($booking->id, $applicantActor, 1)['code']);

        app(ConfirmVenueBookingHandler::class)->handle($booking->id, $ownerActor, 2);
        $result = $assessment->handle($booking->id, $applicantActor, 3);
        $this->assertSame('request_cancellation', $result['mode']);
        $this->assertSame(3, $booking->transitions()->count());
        $this->assertSame(VenueBookingStatusEnum::CONFIRMED, $booking->refresh()->status);

        try {
            $assessment->handle($booking->id, $strangerActor);
            $this->fail('A stranger must not assess cancellation.');
        } catch (VenueBookingTransitionException $exception) {
            $this->assertSame('BOOKING_FORBIDDEN', $exception->errorCode);
        }

        Carbon::setTestNow(CarbonImmutable::parse('2026-08-25 13:00:00', 'Europe/Moscow'));
        $result = $assessment->handle($booking->id, $applicantActor);
        $this->assertSame('unavailable', $result['mode']);
        $this->assertSame('CANCELLATION_WINDOW_CLOSED', $result['code']);
        $this->assertSame(3, $booking->transitions()->count());
    }

    public function test_customer_cancellation_assessment_does_not_withdraw_a_payment_under_review(): void
    {
        [$owner, $ownerActor, $venue] = $this->ownedVenue();
        [$applicant, $applicantActor] = $this->userAndActor();
        $booking = $this->request($venue, $owner, $applicant, $applicantActor, true);
        $held = app(AcceptVenueBookingHandler::class)->handle($booking->id, $ownerActor);
        $assessment = app(\App\Modules\VenueBooking\Application\Services\RentalCancellationAssessment::class);
        $this->assertSame('withdraw', $assessment->handle($booking->id, $applicantActor)['mode']);
        $held->forceFill(['payment_state' => \App\Modules\VenueBooking\Domain\Enums\VenueBookingPaymentState::CLAIMED])->save();
        $this->assertSame('request_cancellation', $assessment->handle($booking->id, $applicantActor)['mode']);
        $this->assertSame(VenueBookingStatusEnum::HELD, $booking->refresh()->status);
        $this->assertSame(2, $booking->transitions()->count());
    }

    public function test_request_is_separate_from_event_and_same_quote_is_idempotent(): void
    {
        [$owner, $ownerActor, $venue] = $this->ownedVenue();
        [$applicant, $applicantActor] = $this->userAndActor();
        $quoteId = $this->quote($venue, $owner, $applicant, requiresPayment: false);
        $handler = app(RequestVenueBookingHandler::class);

        $booking = $handler->handle($applicantActor, $quoteId);
        $repeated = $handler->handle($applicantActor, $quoteId);

        $this->assertTrue($booking->is($repeated));
        $this->assertSame(VenueBookingStatusEnum::REQUESTED, $booking->status);
        $this->assertFalse($booking->status->occupiesVenue());
        $this->assertTrue(VenueBookingStatusEnum::PENDING->occupiesVenue());
        $this->assertNull($booking->event_id);
        $this->assertDatabaseCount('venue_bookings', 1);
        $this->assertDatabaseCount('venue_booking_transitions', 1);
        $this->assertDatabaseHas('venue_booking_parties', [
            'venue_booking_id' => $booking->id,
            'user_id' => $applicant->id,
            'role' => 'applicant',
        ]);
    }

    public function test_new_booking_request_creates_owner_in_app_notification_and_verified_email(): void
    {
        Queue::fake();
        Mail::fake();
        [$owner, , $venue] = $this->ownedVenue();
        [$applicant, $applicantActor] = $this->userAndActor();
        $email = 'owner-booking-'.$owner->id.'@example.test';
        // The verified-contact fixture already owns the primary email.
        // Keep exactly one primary address so the delivery uses $email.
        $this->assertSame(1, Contact::query()
            ->where('contactable_type', 'user')
            ->where('contactable_id', $owner->id)
            ->where('type', ContactTypeEnum::EMAIL)
            ->where('is_primary', true)
            ->update(['value' => $email]));

        $booking = $this->request($venue, $owner, $applicant, $applicantActor, false);
        $outbox = VenueBookingOutboxMessage::query()
            ->where('venue_booking_id', $booking->id)
            ->where('event_type', VenueBookingRequested::class)->firstOrFail();

        // Queue workers publish the outbox in production. Dispatch it here
        // deliberately to exercise the real permission-filtered recipients.
        $this->assertTrue(app(VenueBookingOutboxDispatcher::class)->dispatch($outbox->id));
        $notification = UserNotification::query()
            ->where('user_id', $owner->id)
            ->where('payload->source', UserNotificationSourceEnum::VENUE_BOOKING_REQUESTED->value)
            ->firstOrFail();
        $this->assertSame('Новая заявка на аренду', $notification->title);
        $this->assertSame('Открыть заявку', $notification->action_text);
        $this->assertStringContainsString((string) $booking->public_id, (string) $notification->action_url);
        $this->assertDatabaseMissing('user_notifications', [
            'user_id' => $applicant->id,
            'title' => 'Новая заявка на аренду',
        ]);

        // Sending the queued mail uses the recipient's confirmed email,
        // subject to their selected request-notification preferences.
        (new SendUserNotificationEmailJob($notification->id))->handle();
        Mail::assertSent(UserNotificationMail::class,
            fn (UserNotificationMail $message): bool => $message->hasTo($email));
        $this->assertDatabaseHas('user_notification_deliveries', [
            'user_notification_id' => $notification->id,
            'channel' => 'email',
            'status' => 'sent',
        ]);
    }

    public function test_accepted_personal_invitation_does_not_grant_rental_authority_or_bypass_payment(): void
    {
        Queue::fake();
        Mail::fake();
        config()->set('features.invitations.personal_friends', true);
        config()->set('features.invitations.directed_trust_privacy', true);
        config()->set('features.venue_rental.conversations', true);
        config()->set('features.venue_rental.private_conversations', true);
        [$owner, $ownerActor, $venue] = $this->ownedVenue();
        [$customer, $actor] = $this->userAndActor();
        [$friend, $friendActor] = $this->userAndActor();
        $admin = User::factory()->withVerifiedContact()->create([
            'status' => UserStatusEnum::CONFIRMED, 'system_role' => UserSystemRoleEnum::SUPERADMIN,
        ]);
        $manager = User::factory()->withVerifiedContact()->create([
            'status' => UserStatusEnum::CONFIRMED, 'system_role' => UserSystemRoleEnum::MANAGER,
        ]);
        app(\App\Modules\Venue\Application\Services\VenueAssignedManagerService::class)->assign($venue, $manager, $admin);

        $friends = app(\App\Modules\Invitation\Application\Services\PersonalFriendInvitationService::class);
        $offer = $friends->issue($owner, $friend);
        $this->assertSame('completed', $friends->respond($offer, $friend, 'accept')->status);
        $this->assertTrue(app(\App\Modules\Identity\Application\Services\UserConnectionAccessService::class)->allows($owner, $friend));

        $booking = $this->request($venue, $owner, $customer, $actor, true);
        $chain = app(\App\Modules\VenueBooking\Application\Services\RentalConversationChains::class)->forBooking($booking);
        $this->assertTrue($chain->ready);
        $this->assertSame([
            ['role' => 'customer', 'user_ids' => [$customer->id]],
            ['role' => 'portal', 'user_ids' => [$manager->id]],
            ['role' => 'venue', 'user_ids' => [$owner->id]],
        ], $chain->nodes);
        $this->assertNotContains($friend->id, app(VenueMembershipAccess::class)
            ->allowedUserIdsForVenue($venue, VenuePermissionEnum::VIEW_BOOKING_REQUESTS));
        $outbox = VenueBookingOutboxMessage::query()->where('venue_booking_id', $booking->id)
            ->where('event_type', VenueBookingRequested::class)->firstOrFail();
        $this->assertTrue(app(VenueBookingOutboxDispatcher::class)->dispatch($outbox->id));
        $this->assertDatabaseMissing('user_notifications', [
            'user_id' => $friend->id, 'title' => 'Новая заявка на аренду',
        ]);
        $this->assertDatabaseCount('account_invitations', 1);
        $this->assertDatabaseCount('user_trust_connections', 2);
        $this->assertCount(0, app(\App\Modules\VenueBooking\Application\Services\RentalConversationCards::class)
            ->handle($friend, $friendActor));

        foreach ($chain->edges as $edge) {
            $this->assertNull(app(\App\Modules\VenueBooking\Application\Services\RentalConversationAccess::class)->side($edge, $friend));
            $this->actingAs($friend)->get(route('account.rental-conversations.show', $edge))->assertForbidden();
        }
        foreach ([
            fn () => app(GetBookingDetails::class)->handle($booking, $friendActor),
            fn () => app(AcceptVenueBookingHandler::class)->handle($booking->id, $friendActor),
            fn () => app(RejectVenueBookingHandler::class)->handle($booking->id, $friendActor, 'Недопустимый отказ'),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('Personal trust must not grant commercial authority.');
            } catch (VenueBookingTransitionException $exception) {
                $this->assertSame('BOOKING_FORBIDDEN', $exception->errorCode);
            }
        }
        $this->assertSame(VenueBookingStatusEnum::REQUESTED, $booking->fresh()->status);
        $this->assertNull($booking->fresh()->hold_expires_at);
        $this->assertDatabaseCount('venue_booking_payment_attempts', 0);
        app(AcceptVenueBookingHandler::class)->handle($booking->id, $ownerActor);
        try {
            app(ConfirmVenueBookingHandler::class)->handle($booking->id, $ownerActor);
            $this->fail('Personal trust must not waive payment requirements.');
        } catch (VenueBookingTransitionException $exception) {
            $this->assertSame('PAYMENT_NOT_CONFIRMED', $exception->errorCode);
        }
        $this->assertSame(VenueBookingStatusEnum::HELD, $booking->fresh()->status);
        $this->assertDatabaseCount('venue_booking_transitions', 2);
    }

    public function test_real_booking_notifies_only_accepted_representatives_not_venue_directory_contact(): void
    {
        Queue::fake();
        Mail::fake();
        [$owner, , $venue] = $this->ownedVenue();
        [$delegate] = $this->userAndActor();
        [$customer, $actor] = $this->userAndActor();

        // A venue contact is a directory address, not a recipient identity.
        $directory = $venue->contacts()->create([
            'type' => ContactTypeEnum::EMAIL,
            'value' => 'venue-directory@example.test',
            'is_primary' => true,
        ]);
        $directory->forceFill(['verified_at' => now(), 'is_rental_contact' => true])->save();

        $contract = Contract::query()->create([
            'family' => ContractFamilyEnum::MEMBERSHIP,
            'status' => ContractStatusEnum::ACTIVE,
            'starts_at' => now()->subMinute(),
            'assigned_by' => $owner->id,
            'assigner' => UserParticipationRoleAssignerEnum::USER,
            'comment' => EntityContractManager::COMMENT_MARKER,
        ]);
        $membership = $contract->membership()->create([
            'scope_type' => ContractMembershipScopeTypeEnum::VENUE,
            'scope_id' => $venue->id,
            'user_id' => $delegate->id,
            'access_level' => 'responsible',
            'invitation_status' => \App\Modules\Team\Domain\Enums\TeamInvitationStatusEnum::PENDING,
        ]);
        $contract->permissions()->create(['permission' => VenuePermissionEnum::VIEW_BOOKING_REQUESTS->value]);

        $access = app(VenueMembershipAccess::class);
        $this->assertNotContains($delegate->id, $access->allowedUserIdsForVenue($venue, VenuePermissionEnum::VIEW_BOOKING_REQUESTS));
        $this->assertNotContains($delegate->id, $access->allowedUserIdsForCourt($venue->primaryCourt()->firstOrFail(), VenuePermissionEnum::VIEW_BOOKING_REQUESTS));

        $first = $this->request($venue, $owner, $customer, $actor, false);
        $message = VenueBookingOutboxMessage::query()->where('venue_booking_id', $first->id)
            ->where('event_type', VenueBookingRequested::class)->firstOrFail();
        $this->assertTrue(app(VenueBookingOutboxDispatcher::class)->dispatch($message->id));
        $this->assertDatabaseMissing('user_notifications', [
            'user_id' => $delegate->id, 'title' => 'Новая заявка на аренду',
        ]);
        $ownerNotification = UserNotification::query()->where('user_id', $owner->id)
            ->where('payload->source', UserNotificationSourceEnum::VENUE_BOOKING_REQUESTED->value)->sole();
        (new SendUserNotificationEmailJob($ownerNotification->id))->handle();
        Mail::assertNotSent(UserNotificationMail::class,
            fn (UserNotificationMail $mail): bool => $mail->hasTo('venue-directory@example.test'));
        $this->assertDatabaseCount('account_invitations', 0);
        $this->assertSame(VenueBookingStatusEnum::REQUESTED, $first->fresh()->status);

        // Only a real accepted contract can enter the recipient list.
        app(EntityContractManager::class)->respond($membership, $delegate, true);
        $this->assertContains($delegate->id, $access->allowedUserIdsForVenue($venue, VenuePermissionEnum::VIEW_BOOKING_REQUESTS));
        $second = $this->request($venue, $owner, $customer, $actor, false, '2026-08-26 14:00:00');
        $message = VenueBookingOutboxMessage::query()->where('venue_booking_id', $second->id)
            ->where('event_type', VenueBookingRequested::class)->firstOrFail();
        $this->assertTrue(app(VenueBookingOutboxDispatcher::class)->dispatch($message->id));
        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $delegate->id, 'title' => 'Новая заявка на аренду',
        ]);
        $this->assertSame(VenueBookingStatusEnum::REQUESTED, $second->fresh()->status);
        $this->assertDatabaseCount('venue_booking_payment_attempts', 0);
        $this->assertDatabaseCount('account_invitations', 0);
    }

    public function test_primary_manager_contract_receives_requests_and_unrelated_superadmin_does_not(): void
    {
        Queue::fake();
        Mail::fake();
        [$owner, , $venue] = $this->ownedVenue();
        [$mainResponsible] = $this->userAndActor();
        $unrelatedAdmin = User::factory()->withVerifiedContact()->create([
            'status' => UserStatusEnum::CONFIRMED,
            'system_role' => UserSystemRoleEnum::SUPERADMIN,
        ]);
        $membership = app(EntityContractManager::class)->grantOwner(
            ContractMembershipScopeTypeEnum::VENUE, $venue->id, $mainResponsible, $mainResponsible,
        );
        $this->assertSame('primary_manager', $membership->access_level);
        foreach ([
            VenuePermissionEnum::VIEW_BOOKING_REQUESTS,
            VenuePermissionEnum::CONFIRM_BOOKING_REQUESTS,
            VenuePermissionEnum::REJECT_BOOKING_REQUESTS,
        ] as $permission) {
            $this->assertTrue($membership->contract->permissions->contains('permission', $permission->value));
        }
        $this->assertContains($mainResponsible->id, app(VenueMembershipAccess::class)
            ->allowedUserIdsForCourt($venue->primaryCourt()->firstOrFail(), VenuePermissionEnum::VIEW_BOOKING_REQUESTS));

        [$applicant, $actor] = $this->userAndActor();
        $booking = $this->request($venue, $owner, $applicant, $actor, false);
        $outbox = VenueBookingOutboxMessage::query()
            ->where('venue_booking_id', $booking->id)
            ->where('event_type', VenueBookingRequested::class)->firstOrFail();
        $this->assertTrue(app(VenueBookingOutboxDispatcher::class)->dispatch($outbox->id));
        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $mainResponsible->id, 'title' => 'Новая заявка на аренду',
        ]);
        $this->assertDatabaseMissing('user_notifications', [
            'user_id' => $unrelatedAdmin->id, 'title' => 'Новая заявка на аренду',
        ]);
    }

    public function test_viewing_delegate_gets_notification_and_dialogue_but_cannot_approve_or_reject(): void
    {
        Queue::fake();
        [$owner, , $venue] = $this->ownedVenue();
        [$viewer, $viewerActor] = $this->userAndActor();
        [$applicant, $actor] = $this->userAndActor();
        $delegation = Contract::query()->create([
            'family' => ContractFamilyEnum::MEMBERSHIP,
            'status' => ContractStatusEnum::ACTIVE,
            'starts_at' => now()->subMinute(),
            'assigner' => UserParticipationRoleAssignerEnum::OTHER,
        ]);
        $delegation->membership()->create([
            'scope_type' => ContractMembershipScopeTypeEnum::VENUE,
            'scope_id' => $venue->id,
            'user_id' => $viewer->id,
            'access_level' => 'responsible',
        ]);
        $delegation->permissions()->create([
            'permission' => VenuePermissionEnum::VIEW_BOOKING_REQUESTS->value,
        ]);

        $booking = $this->request($venue, $owner, $applicant, $actor, false);
        $outbox = VenueBookingOutboxMessage::query()
            ->where('venue_booking_id', $booking->id)
            ->where('event_type', VenueBookingRequested::class)->firstOrFail();
        $this->assertTrue(app(VenueBookingOutboxDispatcher::class)->dispatch($outbox->id));
        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $viewer->id, 'title' => 'Новая заявка на аренду',
        ]);
        $actions = app(VenueBookingActionState::class)->for($booking, $viewerActor);
        $this->assertFalse($actions['accept']['allowed']);
        $this->assertFalse($actions['reject']['allowed']);
        $this->assertFalse($actions['confirm']['allowed']);
        $this->assertFalse($actions['cancel']['allowed']);

        $this->expectException(VenueBookingTransitionException::class);
        app(AcceptVenueBookingHandler::class)->handle($booking->id, $viewerActor);
    }

    public function test_approval_and_rejection_are_independent_delegated_actions(): void
    {
        [$owner, , $venue] = $this->ownedVenue();
        [$approver, $approverActor] = $this->userAndActor();
        [$rejector, $rejectorActor] = $this->userAndActor();
        [$applicant, $actor] = $this->userAndActor();

        foreach ([
            [$approver, VenuePermissionEnum::CONFIRM_BOOKING_REQUESTS],
            [$rejector, VenuePermissionEnum::REJECT_BOOKING_REQUESTS],
        ] as [$delegate, $right]) {
            $contract = Contract::query()->create([
                'family' => ContractFamilyEnum::MEMBERSHIP,
                'status' => ContractStatusEnum::ACTIVE,
                'starts_at' => now()->subMinute(),
                'assigner' => UserParticipationRoleAssignerEnum::OTHER,
            ]);
            $contract->membership()->create([
                'scope_type' => ContractMembershipScopeTypeEnum::VENUE,
                'scope_id' => $venue->id,
                'user_id' => $delegate->id,
                'access_level' => 'responsible',
            ]);
            $contract->permissions()->createMany([
                ['permission' => VenuePermissionEnum::VIEW_BOOKING_REQUESTS->value],
                ['permission' => $right->value],
            ]);
        }

        $booking = $this->request($venue, $owner, $applicant, $actor, false);
        $approverActions = app(VenueBookingActionState::class)->for($booking, $approverActor);
        $rejectorActions = app(VenueBookingActionState::class)->for($booking, $rejectorActor);
        $this->assertTrue($approverActions['accept']['allowed']);
        $this->assertFalse($approverActions['reject']['allowed']);
        $this->assertFalse($approverActions['cancel']['allowed']);
        $this->assertFalse($rejectorActions['accept']['allowed']);
        $this->assertTrue($rejectorActions['reject']['allowed']);
        $this->assertTrue($rejectorActions['cancel']['allowed']);

        $rejected = app(RejectVenueBookingHandler::class)
            ->handle($booking->id, $rejectorActor, 'Нет свободного зала');
        $this->assertSame(VenueBookingStatusEnum::REJECTED, $rejected->status);
    }

    public function test_existing_five_permission_primary_manager_contract_is_upgraded(): void
    {
        [$user] = $this->userAndActor();
        $venue = Venue::factory()->create();
        $membership = app(EntityContractManager::class)->grantOwner(
            ContractMembershipScopeTypeEnum::VENUE, $venue->id, $user, $user,
        );
        $membership->contract->permissions()->whereIn('permission', [
            VenuePermissionEnum::VIEW_BOOKING_REQUESTS->value,
            VenuePermissionEnum::CONFIRM_BOOKING_REQUESTS->value,
            VenuePermissionEnum::REJECT_BOOKING_REQUESTS->value,
        ])->delete();

        $this->assertFalse(app(VenueMembershipAccess::class)->allows(
            $user, $venue, VenuePermissionEnum::VIEW_BOOKING_REQUESTS,
        ));
        $migration = require database_path('migrations/2026_11_14_171500_split_venue_booking_contract_permissions.php');
        $migration->up();
        foreach ([
            VenuePermissionEnum::VIEW_BOOKING_REQUESTS,
            VenuePermissionEnum::CONFIRM_BOOKING_REQUESTS,
            VenuePermissionEnum::REJECT_BOOKING_REQUESTS,
        ] as $right) {
            $this->assertTrue(app(VenueMembershipAccess::class)->allows($user, $venue, $right));
        }
        // Idempotent when deploy reruns a migration.
        $migration->up();
        $this->assertSame(3, $membership->contract->permissions()
            ->whereIn('permission', [
                VenuePermissionEnum::VIEW_BOOKING_REQUESTS->value,
                VenuePermissionEnum::CONFIRM_BOOKING_REQUESTS->value,
                VenuePermissionEnum::REJECT_BOOKING_REQUESTS->value,
            ])->count());
    }

    public function test_app_theme_incoming_list_and_booking_detail_render_for_superadmin(): void
    {
        [$owner, , $venue] = $this->ownedVenue();
        [$applicant, $actor] = $this->userAndActor();
        $booking = $this->request($venue, $owner, $applicant, $actor, false);
        $owner->forceFill(['system_role' => UserSystemRoleEnum::SUPERADMIN])->save();
        config(['themes.active' => 'mskba_app', 'features.venue_rental.portal' => true]);
        $this->app->forgetInstance(ThemeResolver::class);
        View::getFinder()->replaceNamespace('theme', resource_path('themes/mskba_app/views'));

        $this->actingAs($owner)->get(route('account.venue-bookings.inbox'))
            ->assertOk()->assertSee('Входящие заявки на аренду')
            ->assertSee($booking->public_id);
        $this->get(route('account.venue-bookings.show', $booking))
            ->assertOk()->assertSee('Детали бронирования')
            ->assertSee('Принять заявку')
            ->assertSee('data-booking-id="'.$booking->public_id.'"', false);
        $this->actingAs($applicant)->get(route('account.venue-bookings.index'))
            ->assertOk()->assertSee('Мои бронирования')
            ->assertSee($booking->public_id);
    }

    public function test_app_theme_rental_quote_page_prefills_fields_and_hides_undiscounted_commissions(): void
    {
        [$owner, , $venue] = $this->ownedVenue();
        [$applicant] = $this->userAndActor();
        $this->quote($venue, $owner, $applicant, false);

        config(['themes.active' => 'mskba_app']);
        $this->app->forgetInstance(ThemeResolver::class);
        View::getFinder()->replaceNamespace('theme', resource_path('themes/mskba_app/views'));

        $this->actingAs($applicant)->post(route('venues.rental.quote', $venue->id), [
            'venue_court_id' => $venue->primaryCourt()->firstOrFail()->id,
            'starts_at' => '2026-08-26T12:00',
            'duration_minutes' => 60,
            'scope' => 'whole',
        ])->assertOk()
            ->assertSee('value="2026-08-26T12:00"', false)
            ->assertSee('data-rental-court', false)
            ->assertSee('data-venue-day-date=', false)
            ->assertSee('data-quote-status-url=', false)
            ->assertSee('Итого:')
            ->assertDontSee('Комиссия MSKBA')
            ->assertDontSee('Аренда после скидок')
            ->assertDontSee('app-rental-pricing__discount');
    }

    public function test_rental_quote_form_preserves_selected_time_after_overnight_rejection(): void
    {
        [$owner, , $venue] = $this->ownedVenue();
        [$applicant] = $this->userAndActor();
        $this->quote($venue, $owner, $applicant, false);

        config(['themes.active' => 'mskba_app']);
        $this->app->forgetInstance(ThemeResolver::class);
        View::getFinder()->replaceNamespace('theme', resource_path('themes/mskba_app/views'));

        $this->actingAs($applicant)->post(route('venues.rental.quote', $venue->id), [
            'venue_court_id' => $venue->primaryCourt()->firstOrFail()->id,
            'starts_at' => '2026-08-26T23:30',
            'duration_minutes' => 60,
            'scope' => 'whole',
        ])->assertUnprocessable()
            ->assertSee('Аренда должна завершаться не позднее 00:00 следующих суток.')
            ->assertSee('value="2026-08-26T23:30"', false)
            ->assertSee('value="60"', false);
    }

    public function test_live_quote_status_invalidates_an_occupied_slot_and_request_is_rejected(): void
    {
        [$owner, $ownerActor, $venue] = $this->ownedVenue();
        [$firstUser, $firstActor] = $this->userAndActor();
        [$secondUser, $secondActor] = $this->userAndActor();
        $firstQuote = $this->quote($venue, $owner, $firstUser, false);
        $secondQuote = $this->quote($venue, $owner, $secondUser, false);

        $statusUrl = route('venues.rental.quote.status', [
            'venue' => $venue->id, 'quote_id' => $secondQuote,
        ]);
        $this->getJson($statusUrl)
            ->assertOk()->assertJsonPath('available', true);

        $first = app(RequestVenueBookingHandler::class)->handle($firstActor, $firstQuote);
        app(AcceptVenueBookingHandler::class)->handle($first->id, $ownerActor);

        $this->getJson($statusUrl)
            ->assertOk()->assertJsonPath('available', false)
            ->assertJsonPath('reason', 'unavailable');

        try {
            app(RequestVenueBookingHandler::class)->handle($secondActor, $secondQuote);
            $this->fail('Occupied quote must not create another booking.');
        } catch (VenueBookingTransitionException $exception) {
            $this->assertSame('BOOKING_CONFLICT', $exception->errorCode);
        }
        $this->assertDatabaseCount('venue_bookings', 1);
        $this->assertDatabaseCount('venue_booking_quotes', 2);
    }

    public function test_hidden_court_invalidates_unused_quote_without_cancelling_existing_booking(): void
    {
        [$owner, , $venue] = $this->ownedVenue();
        [$firstUser, $firstActor] = $this->userAndActor();
        [$secondUser, $secondActor] = $this->userAndActor();
        $firstQuote = $this->quote($venue, $owner, $firstUser, false);
        $secondQuote = $this->quote($venue, $owner, $secondUser, false);
        $requests = app(RequestVenueBookingHandler::class);
        $existing = $requests->handle($firstActor, $firstQuote);

        $venue->primaryCourt()->firstOrFail()->update(['is_published' => false]);
        $this->getJson(route('venues.rental.quote.status', [
            'venue' => $venue->id, 'quote_id' => $secondQuote,
        ]))->assertOk()->assertJsonPath('available', false)
            ->assertJsonPath('reason', 'unavailable');

        try {
            $requests->handle($secondActor, $secondQuote);
            $this->fail('A hidden court must not accept a new public rental request.');
        } catch (VenueBookingTransitionException $exception) {
            $this->assertSame('BOOKING_SCOPE_UNAVAILABLE', $exception->errorCode);
        }

        $this->assertSame($existing->id, $requests->handle($firstActor, $firstQuote)->id);
        $this->assertSame(VenueBookingStatusEnum::REQUESTED, $existing->fresh()->status);
        $this->assertDatabaseCount('venue_bookings', 1);
        $this->assertDatabaseCount('venue_booking_payment_attempts', 0);
    }

    public function test_live_quote_status_marks_expired_without_creating_a_booking(): void
    {
        [$owner, , $venue] = $this->ownedVenue();
        [$user] = $this->userAndActor();
        $quoteId = $this->quote($venue, $owner, $user, false);
        Carbon::setTestNow(CarbonImmutable::parse('2026-08-25 10:20:00', 'Europe/Moscow'));

        $this->getJson(route('venues.rental.quote.status', [
            'venue' => $venue->id, 'quote_id' => $quoteId,
        ]))->assertOk()->assertJsonPath('available', false)
            ->assertJsonPath('reason', 'expired');
        $this->assertDatabaseCount('venue_bookings', 0);
    }

    public function test_free_booking_follows_requested_held_confirmed_history(): void
    {
        [$owner, $ownerActor, $venue] = $this->ownedVenue();
        [$applicant, $applicantActor] = $this->userAndActor();
        $booking = $this->request($venue, $owner, $applicant, $applicantActor, false);

        $held = app(AcceptVenueBookingHandler::class)->handle($booking->id, $ownerActor, 1);
        $confirmed = app(ConfirmVenueBookingHandler::class)->handle($booking->id, $ownerActor, 2);

        $this->assertSame(VenueBookingStatusEnum::HELD, $held->status);
        $this->assertTrue($held->status->occupiesVenue());
        $this->assertSame(VenueBookingStatusEnum::CONFIRMED, $confirmed->status);
        $this->assertSame(3, $confirmed->optimistic_version);
        $this->assertNull($confirmed->event_id);
        $this->assertSame(
            ['requested', 'held', 'confirmed'],
            $confirmed->transitions->pluck('to_status')->map->value->all(),
        );
    }

    public function test_paid_booking_cannot_be_confirmed_without_confirmed_payment(): void
    {
        [$owner, $ownerActor, $venue] = $this->ownedVenue();
        [$applicant, $applicantActor] = $this->userAndActor();
        $booking = $this->request($venue, $owner, $applicant, $applicantActor, true);
        app(AcceptVenueBookingHandler::class)->handle($booking->id, $ownerActor);

        try {
            app(ConfirmVenueBookingHandler::class)->handle($booking->id, $ownerActor);
            $this->fail('Paid booking must not confirm before payment.');
        } catch (VenueBookingTransitionException $exception) {
            $this->assertSame('PAYMENT_NOT_CONFIRMED', $exception->errorCode);
        }

        $this->assertSame(VenueBookingStatusEnum::HELD, $booking->refresh()->status);
        $this->assertDatabaseCount('venue_booking_transitions', 2);
    }

    public function test_reject_cancel_expire_are_terminal_and_do_not_append_invalid_history(): void
    {
        [$owner, $ownerActor, $venue] = $this->ownedVenue();

        [$firstApplicant, $firstActor] = $this->userAndActor();
        $rejected = $this->request($venue, $owner, $firstApplicant, $firstActor, false);
        app(RejectVenueBookingHandler::class)->handle($rejected->id, $ownerActor, 'Нет доступа');
        $this->assertSame('Нет доступа', $rejected->fresh('transitions')->transitions->last()->reason);
        $this->assertSame('Нет доступа', app(GetBookingDetails::class)->handle($rejected->fresh(), $firstActor)['status_reason']);
        $this->assertInvalidTransitionLeavesHistory($rejected, fn () => app(AcceptVenueBookingHandler::class)->handle($rejected->id, $ownerActor));

        [$secondApplicant, $secondActor] = $this->userAndActor();
        $cancelled = $this->request($venue, $owner, $secondApplicant, $secondActor, false, '2026-08-26 15:00:00');
        app(CancelVenueBookingHandler::class)->handle($cancelled->id, $secondActor, 'Передумал');
        $this->assertSame('Передумал', $cancelled->fresh('transitions')->transitions->last()->reason);
        $this->assertInvalidTransitionLeavesHistory($cancelled, fn () => app(RejectVenueBookingHandler::class)->handle($cancelled->id, $ownerActor));

        [$thirdApplicant, $thirdActor] = $this->userAndActor();
        $expired = $this->request($venue, $owner, $thirdApplicant, $thirdActor, false, '2026-08-26 18:00:00');
        app(AcceptVenueBookingHandler::class)->handle($expired->id, $ownerActor);
        Carbon::setTestNow(CarbonImmutable::parse('2026-08-25 10:31:00', 'Europe/Moscow'));
        app(ExpireVenueBookingHandler::class)->handle($expired->id, app(CurrentActorResolver::class)->system());

        $this->assertSame(VenueBookingStatusEnum::EXPIRED, $expired->refresh()->status);
        $this->assertFalse($expired->status->occupiesVenue());
    }

    public function test_stale_optimistic_version_and_unauthorized_decision_are_rejected(): void
    {
        [$owner, $ownerActor, $venue] = $this->ownedVenue();
        [$applicant, $applicantActor] = $this->userAndActor();
        [, $strangerActor] = $this->userAndActor();
        $booking = $this->request($venue, $owner, $applicant, $applicantActor, false);

        try {
            app(AcceptVenueBookingHandler::class)->handle($booking->id, $strangerActor);
            $this->fail('Stranger must not decide booking.');
        } catch (VenueBookingTransitionException $exception) {
            $this->assertSame('BOOKING_FORBIDDEN', $exception->errorCode);
        }

        app(AcceptVenueBookingHandler::class)->handle($booking->id, $ownerActor, 1);

        try {
            app(ConfirmVenueBookingHandler::class)->handle($booking->id, $ownerActor, 1);
            $this->fail('Stale version must be rejected.');
        } catch (VenueBookingTransitionException $exception) {
            $this->assertSame('BOOKING_VERSION_CONFLICT', $exception->errorCode);
        }

        $this->assertDatabaseCount('venue_booking_transitions', 2);
    }

    public function test_cancellation_assessment_http_is_private_and_read_only(): void
    {
        [$owner, $ownerActor, $venue] = $this->ownedVenue();
        [$applicant, $applicantActor] = $this->userAndActor();
        [$stranger] = $this->userAndActor();
        $booking = $this->request($venue, $owner, $applicant, $applicantActor, false);
        $url = route('account.venue-bookings.cancellation-assessment', $booking);

        $this->getJson($url)->assertUnauthorized();
        $this->actingAs($stranger)->getJson($url)->assertForbidden();
        $this->actingAs($owner)->getJson($url)->assertForbidden();
        $response = $this->actingAs($applicant)->getJson($url)
            ->assertOk()->assertJsonPath('mode', 'withdraw')->assertJsonPath('version', 1);
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->getJson($url.'?version=invalid')->assertUnprocessable();
        app(AcceptVenueBookingHandler::class)->handle($booking->id, $ownerActor, 1);
        app(ConfirmVenueBookingHandler::class)->handle($booking->id, $ownerActor, 2);
        $this->getJson($url.'?version=1')->assertOk()
            ->assertJsonPath('mode', 'unavailable')->assertJsonPath('code', 'BOOKING_VERSION_CONFLICT');
        $this->getJson($url.'?version=3')->assertOk()
            ->assertJsonPath('mode', 'request_cancellation');
        $this->assertSame(VenueBookingStatusEnum::CONFIRMED, $booking->refresh()->status);
        $this->assertSame(3, $booking->transitions()->count());
    }

    public function test_status_api_returns_server_actions_and_blocks_idor(): void
    {
        [$owner, , $venue] = $this->ownedVenue();
        [$applicant, $applicantActor] = $this->userAndActor();
        [$stranger] = $this->userAndActor();
        $booking = $this->request($venue, $owner, $applicant, $applicantActor, false);

        $this->actingAs($applicant)
            ->getJson(route('account.venue-bookings.show', $booking))
            ->assertOk()
            ->assertJsonPath('status', 'requested')
            ->assertJsonPath('event_id', null)
            ->assertJsonPath('actions.accept.allowed', false)
            ->assertJsonPath('actions.accept.reason', 'BOOKING_FORBIDDEN')
            ->assertJsonPath('actions.cancel.allowed', true);

        $this->actingAs($owner)
            ->getJson(route('account.venue-bookings.show', $booking))
            ->assertOk()
            ->assertJsonPath('actions.accept.allowed', true)
            ->assertJsonPath('actions.reject.allowed', true)
            ->assertJsonPath('actions.confirm.reason', 'STATUS_NOT_HELD');

        $this->actingAs($stranger)
            ->getJson(route('account.venue-bookings.show', $booking))
            ->assertForbidden();
    }

    public function test_http_request_and_decision_ignore_client_status(): void
    {
        [$owner, , $venue] = $this->ownedVenue();
        [$applicant] = $this->userAndActor();
        $quoteId = $this->quote($venue, $owner, $applicant, false);

        $response = $this->actingAs($applicant)
            ->withHeader('Idempotency-Key', '10000000-0000-4000-8000-000000000001')
            ->postJson(route('account.venue-bookings.store'), [
                'quote_id' => $quoteId,
                'status' => 'confirmed',
                'event_id' => 999,
            ])->assertCreated()->assertJsonPath('status', 'requested');
        $this->postJson(route('account.venue-bookings.store'), [
            'quote_id' => $quoteId,
        ])->assertCreated()
            ->assertJsonPath('booking_id', $response->json('booking_id'));
        $booking = VenueBooking::query()->where('public_id', $response->json('booking_id'))->firstOrFail();

        $this->actingAs($owner)
            ->withHeader('Idempotency-Key', '10000000-0000-4000-8000-000000000002')
            ->postJson(route('account.venue-bookings.accept', $booking), [
                'version' => 1,
                'status' => 'confirmed',
            ])->assertOk()
            ->assertJsonPath('status', 'held')
            ->assertJsonPath('version', 2);

        $this->assertNull($booking->refresh()->event_id);
        $this->assertSame(1, $booking->transitions()->where('to_status', VenueBookingStatusEnum::REQUESTED->value)->count());
    }

    public function test_mutating_http_api_requires_idempotency_key(): void
    {
        [$owner, , $venue] = $this->ownedVenue();
        [$applicant] = $this->userAndActor();
        $quoteId = $this->quote($venue, $owner, $applicant, false);

        $this->actingAs($applicant)->postJson(route('account.venue-bookings.store'), [
            'quote_id' => $quoteId,
        ])->assertUnprocessable();
        $this->assertDatabaseCount('venue_bookings', 0);
    }

    public function test_status_cannot_be_updated_outside_lifecycle(): void
    {
        [$owner, , $venue] = $this->ownedVenue();
        [$applicant, $applicantActor] = $this->userAndActor();
        $booking = $this->request($venue, $owner, $applicant, $applicantActor, false);

        $this->expectException(LogicException::class);
        $booking->update(['status' => VenueBookingStatusEnum::CONFIRMED]);
    }

    public function test_booking_http_routes_are_hidden_while_feature_is_disabled(): void
    {
        [$user] = $this->userAndActor();
        config()->set('features.venue_rental.rental_flow', false);

        $this->actingAs($user)->postJson(route('account.venue-bookings.store'), [
            'quote_id' => '00000000-0000-0000-0000-000000000000',
        ])->assertNotFound()
            ->assertJsonPath('code', 'feature_disabled');
    }

    public function test_whole_and_halves_use_half_open_conflict_geometry(): void
    {
        [$owner, $ownerActor, $venue] = $this->ownedVenue();
        [$firstApplicant, $firstActor] = $this->userAndActor();
        [$secondApplicant, $secondActor] = $this->userAndActor();
        [$wholeApplicant, $wholeActor] = $this->userAndActor();
        $halfA = $this->request($venue, $owner, $firstApplicant, $firstActor, false, '2026-08-26 12:00:00', VenueBookingScopeEnum::HALF_A);
        $halfB = $this->request($venue, $owner, $secondApplicant, $secondActor, false, '2026-08-26 12:00:00', VenueBookingScopeEnum::HALF_B);
        $whole = $this->request($venue, $owner, $wholeApplicant, $wholeActor, false, '2026-08-26 12:00:00');

        app(AcceptVenueBookingHandler::class)->handle($halfA->id, $ownerActor);
        app(AcceptVenueBookingHandler::class)->handle($halfB->id, $ownerActor);
        EventFacade::fake([VenueBookingHeld::class]);

        $this->actingAs($owner)
            ->withHeader('Idempotency-Key', '10000000-0000-4000-8000-000000000003')
            ->postJson(route('account.venue-bookings.accept', $whole), ['version' => 1])
            ->assertConflict()
            ->assertJsonPath('code', 'BOOKING_CONFLICT')
            ->assertJsonPath('suggested_starts_at.0', '2026-08-26T10:00:00+00:00');
        $this->assertSame(VenueBookingStatusEnum::REQUESTED, $whole->refresh()->status);
        $this->assertSame(1, $whole->transitions()->count());
        $this->assertSame(1, Cache::get('metrics:venue_booking:conflicts'));
        EventFacade::assertNotDispatched(VenueBookingHeld::class);

        [$thirdApplicant, $thirdActor] = $this->userAndActor();
        $adjacent = $this->request($venue, $owner, $thirdApplicant, $thirdActor, false, '2026-08-26 13:00:00', VenueBookingScopeEnum::HALF_A);
        app(AcceptVenueBookingHandler::class)->handle($adjacent->id, $ownerActor);
        $this->assertSame(VenueBookingStatusEnum::HELD, $adjacent->refresh()->status);
    }

    public function test_same_half_and_legacy_pending_block_hold(): void
    {
        [$owner, $ownerActor, $venue] = $this->ownedVenue();
        [$firstApplicant, $firstActor] = $this->userAndActor();
        [$secondApplicant, $secondActor] = $this->userAndActor();
        $first = $this->request($venue, $owner, $firstApplicant, $firstActor, false, '2026-08-26 15:00:00', VenueBookingScopeEnum::HALF_A);
        $second = $this->request($venue, $owner, $secondApplicant, $secondActor, false, '2026-08-26 15:30:00', VenueBookingScopeEnum::HALF_A);
        app(AcceptVenueBookingHandler::class)->handle($first->id, $ownerActor);

        $this->expectConflict(fn () => app(AcceptVenueBookingHandler::class)->handle($second->id, $ownerActor));

        [$thirdApplicant, $thirdActor] = $this->userAndActor();
        $rental = $this->request($venue, $owner, $thirdApplicant, $thirdActor, false, '2026-08-26 18:00:00');
        // Mirror the legacy event writer: normalize venue-local instants before SQL binding.
        $databaseTimezone = \Illuminate\Support\Facades\DB::connection()->getConfig('timezone') ?: config('app.timezone', 'UTC');
        $event = Event::factory()->create([
            'venue_id' => $venue->id,
            'organizer_actor_id' => $ownerActor->id,
            'starts_at' => CarbonImmutable::parse('2026-08-26 18:00:00', 'Europe/Moscow')->setTimezone($databaseTimezone),
            'ends_at' => CarbonImmutable::parse('2026-08-26 19:00:00', 'Europe/Moscow')->setTimezone($databaseTimezone),
        ]);
        $legacy = LegacyVenueBooking::query()->create([
            'venue_id' => $venue->id,
            'event_id' => $event->id,
            'created_by_actor_id' => $ownerActor->id,
            'status' => VenueBookingStatusEnum::PENDING,
            'scope' => VenueBookingScopeEnum::WHOLE,
            'starts_at' => $event->starts_at,
            'ends_at' => $event->ends_at,
        ]);

        $legacy->refresh();
        $rental->refresh();
        $this->assertTrue($rental->starts_at->equalTo($legacy->starts_at));
        $this->assertTrue($rental->ends_at->equalTo($legacy->ends_at));
        $this->assertSame($rental->venue_court_id, $legacy->venue_court_id);
        $this->expectConflict(fn () => app(AcceptVenueBookingHandler::class)->handle($rental->id, $ownerActor));
        $this->assertSame(VenueBookingStatusEnum::REQUESTED, $rental->fresh()->status);
        $this->assertSame(VenueBookingStatusEnum::PENDING, $legacy->fresh()->status);
    }

    public function test_half_is_revalidated_when_hold_is_acquired(): void
    {
        [$owner, $ownerActor, $venue] = $this->ownedVenue();
        [$applicant, $applicantActor] = $this->userAndActor();
        $booking = $this->request($venue, $owner, $applicant, $applicantActor, false, '2026-08-26 12:00:00', VenueBookingScopeEnum::HALF_A);
        $venue->primaryCourt()->firstOrFail()->update(['supports_halves' => false, 'allows_halves' => false]);

        try {
            app(AcceptVenueBookingHandler::class)->handle($booking->id, $ownerActor);
            $this->fail('Half hold must revalidate physical venue zones.');
        } catch (VenueBookingTransitionException $exception) {
            $this->assertSame('BOOKING_SCOPE_UNAVAILABLE', $exception->errorCode);
        }

        $this->assertSame(VenueBookingStatusEnum::REQUESTED, $booking->refresh()->status);
    }

    public function test_same_command_key_replays_result_and_different_payload_conflicts(): void
    {
        [$owner, $ownerActor, $venue] = $this->ownedVenue();
        [$applicant, $applicantActor] = $this->userAndActor();
        $booking = $this->request($venue, $owner, $applicant, $applicantActor, false);
        $key = '20000000-0000-4000-8000-000000000001';
        $handler = app(AcceptVenueBookingHandler::class);

        $first = $handler->handle($booking->id, $ownerActor, 1, $key);
        $replayed = $handler->handle($booking->id, $ownerActor, 1, $key);

        $this->assertTrue($first->is($replayed));
        $this->assertSame(2, $booking->transitions()->count());
        $heldTransition = $booking->transitions()->where('to_status', VenueBookingStatusEnum::HELD->value)->firstOrFail();
        $this->assertNotNull($heldTransition->command_receipt_id);
        $this->assertSame($key, $heldTransition->correlation_id);
        $this->assertSame(1, VenueBookingOutboxMessage::query()
            ->where('venue_booking_id', $booking->id)
            ->where('event_type', VenueBookingHeld::class)
            ->count());

        try {
            $handler->handle($booking->id, $ownerActor, 2, $key);
            $this->fail('Same key with another payload must conflict.');
        } catch (VenueBookingIdempotencyException $exception) {
            $this->assertSame('IDEMPOTENCY_KEY_REUSED', $exception->errorCode);
        }
    }

    public function test_outbox_retries_after_dispatch_failure_and_publishes_once_when_successful(): void
    {
        [$owner, $ownerActor, $venue] = $this->ownedVenue();
        [$applicant, $applicantActor] = $this->userAndActor();
        $booking = $this->request($venue, $owner, $applicant, $applicantActor, false);
        app(AcceptVenueBookingHandler::class)->handle($booking->id, $ownerActor);
        $message = VenueBookingOutboxMessage::query()
            ->where('venue_booking_id', $booking->id)
            ->where('event_type', VenueBookingHeld::class)
            ->firstOrFail();
        $message->update([
            'status' => 'pending',
            'attempts' => 0,
            'available_at' => now(),
            'published_at' => null,
        ]);
        $dispatcher = app(VenueBookingOutboxDispatcher::class);

        EventFacade::listen(VenueBookingHeld::class, static fn () => throw new RuntimeException('listener failed'));
        try {
            $dispatcher->dispatch($message->id);
            $this->fail('Listener failure must keep outbox message retryable.');
        } catch (RuntimeException) {
            $this->assertSame('pending', $message->refresh()->status);
            $this->assertSame(1, $message->attempts);
        } finally {
            EventFacade::forget(VenueBookingHeld::class);
        }

        $message->update(['available_at' => now()]);
        EventFacade::fake([VenueBookingHeld::class]);
        $this->assertTrue($dispatcher->dispatch($message->id));
        EventFacade::assertDispatched(
            VenueBookingHeld::class,
            fn (VenueBookingHeld $event): bool => $event->bookingId === $booking->id
                && $event->messageId === $message->message_id,
        );
        $this->assertFalse($dispatcher->dispatch($message->id));
        $this->assertSame('published', $message->refresh()->status);

        $stale = VenueBookingOutboxMessage::query()
            ->where('venue_booking_id', $booking->id)
            ->where('event_type', VenueBookingRequested::class)
            ->firstOrFail();
        $stale->update([
            'status' => 'processing',
            'processing_started_at' => now()->subMinutes(6),
            'published_at' => null,
        ]);
        EventFacade::fake([VenueBookingRequested::class]);
        $this->assertSame(1, $dispatcher->dispatchPending());
        $this->assertSame('published', $stale->refresh()->status);
    }

    public function test_event_consumer_deduplicates_and_rolls_back_failed_effect(): void
    {
        $consumer = app(VenueBookingEventConsumer::class);
        $calls = 0;
        $messageId = '30000000-0000-4000-8000-000000000001';

        $this->assertTrue($consumer->once('test.listener', $messageId, function () use (&$calls): void {
            $calls++;
        }));
        $this->assertFalse($consumer->once('test.listener', $messageId, function () use (&$calls): void {
            $calls++;
        }));
        $this->assertSame(1, $calls);

        try {
            $consumer->once('test.failing-listener', $messageId, static fn () => throw new RuntimeException('effect failed'));
            $this->fail('Failed consumer effect must roll back its receipt.');
        } catch (RuntimeException) {
            $this->assertDatabaseMissing('venue_booking_event_consumptions', [
                'consumer' => 'test.failing-listener',
                'message_id' => $messageId,
            ]);
        }
    }

    private function assertInvalidTransitionLeavesHistory(VenueBooking $booking, callable $command): void
    {
        $before = $booking->transitions()->count();

        try {
            $command();
            $this->fail('Terminal booking must reject another transition.');
        } catch (VenueBookingTransitionException) {
            $this->assertSame($before, $booking->transitions()->count());
        }
    }

    private function request(
        Venue $venue,
        User $owner,
        User $applicant,
        Actor $applicantActor,
        bool $requiresPayment,
        string $start = '2026-08-26 12:00:00',
        VenueBookingScopeEnum $scope = VenueBookingScopeEnum::WHOLE,
    ): VenueBooking {
        return app(RequestVenueBookingHandler::class)->handle(
            $applicantActor,
            $this->quote($venue, $owner, $applicant, $requiresPayment, $start, $scope),
        );
    }

    private function quote(
        Venue $venue,
        User $owner,
        User $applicant,
        bool $requiresPayment,
        string $start = '2026-08-26 12:00:00',
        VenueBookingScopeEnum $scope = VenueBookingScopeEnum::WHOLE,
    ): string {
        app(PublishVenueBookingPolicyHandler::class)->handle($venue, $owner, $this->policyData($requiresPayment));
        $quote = app(QuoteVenueBookingHandler::class)->handle(
            $venue,
            CarbonImmutable::parse($start, 'Europe/Moscow'),
            60,
            $scope,
            $applicant,
        );

        return $quote->publicId;
    }

    /** @return array{User, Actor, Venue} */
    private function ownedVenue(): array
    {
        [$owner, $actor] = $this->userAndActor();
        $venue = Venue::factory()->create([
            'status' => VenueStatusEnum::CONFIRMED,
            'operational_status' => VenueOperationalStatusEnum::ACTIVE,
        ]);
        $venue->characteristics()->create(['hoops_count' => 2]);
        $venue->primaryCourt()->firstOrFail()->update([
            'hoops_count' => 2,
            'supports_halves' => true,
            'allows_whole' => true,
            'allows_halves' => true,
        ]);
        $venue->schedule()->create(['timezone' => 'Europe/Moscow']);
        $contract = Contract::query()->create([
            'family' => ContractFamilyEnum::MEMBERSHIP,
            'status' => ContractStatusEnum::ACTIVE,
            'starts_at' => now()->subMinute(),
            'assigner' => UserParticipationRoleAssignerEnum::OTHER,
        ]);
        $contract->membership()->create([
            'scope_type' => ContractMembershipScopeTypeEnum::VENUE,
            'scope_id' => $venue->id,
            'user_id' => $owner->id,
            'access_level' => VenueMembershipAccessLevelEnum::OWNER,
        ]);
        $contract->permissions()->createMany(array_map(
            static fn (VenuePermissionEnum $permission): array => ['permission' => $permission->value],
            VenueMembershipAccessLevelEnum::OWNER->defaultPermissions(),
        ));

        // Test fixture: the representative has confirmed this day's occupancy.
        app(\App\Modules\Venue\Application\Services\ManualCourtOccupancy::class)->write($venue->primaryCourt()->firstOrFail(),
            [['date' => '2026-08-26', 'start' => 0, 'end' => 1440]], 'available', $owner->id);
        return [$owner, $actor, $venue];
    }

    /** @return array{User, Actor} */
    private function userAndActor(): array
    {
        $user = User::factory()->withVerifiedContact()->create(['status' => UserStatusEnum::CONFIRMED]);
        $actor = app(CurrentActorResolver::class)->resolve($user, null);

        return [$user, $actor];
    }

    /** @return array<string, mixed> */
    private function policyData(bool $requiresPayment): array
    {
        return [
            'is_enabled' => true,
            'allows_whole' => true,
            'allows_halves' => true,
            'minimum_duration_minutes' => 60,
            'maximum_duration_minutes' => 180,
            'time_step_minutes' => 30,
            'minimum_lead_time_minutes' => 120,
            'maximum_advance_days' => 90,
            'currency' => 'RUB',
            'whole_price_per_step_minor' => $requiresPayment ? 500 : 0,
            'half_price_per_step_minor' => $requiresPayment ? 300 : 0,
            'hold_duration_minutes' => 30,
            'requires_payment' => $requiresPayment,
            'payment_window_minutes' => $requiresPayment ? 30 : null,
            'quote_validity_minutes' => 15,
            'cancellation_before_minutes' => 1440,
        ];
    }

    private function expectConflict(callable $command): void
    {
        try {
            $command();
            $this->fail('Overlapping protected booking must be rejected.');
        } catch (VenueBookingTransitionException $exception) {
            $this->assertSame('BOOKING_CONFLICT', $exception->errorCode);
        }
    }
}
