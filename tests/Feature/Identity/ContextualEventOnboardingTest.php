<?php

namespace Tests\Feature\Identity;

use App\Modules\Contact\Domain\Models\Contact;
use App\Modules\Contact\Presentation\Mail\ContactVerificationCodeMail;
use App\Modules\Event\Domain\Enums\EventStatusEnum;
use App\Modules\Event\Domain\Enums\EventVisibilityEnum;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Identity\Application\Services\CurrentActorResolver;
use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Models\ContextualActionIntent;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Identity\Presentation\Mail\ContextualWelcomeMail;
use App\Presentation\Theming\ThemeResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\View;
use Tests\TestCase;

final class ContextualEventOnboardingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['themes.active' => 'mskba_app', 'mail.default' => 'smtp']);
        $this->app->forgetInstance(ThemeResolver::class);
        View::getFinder()->replaceNamespace('theme', resource_path('themes/mskba_app/views'));
        Mail::fake();
    }

    private function fixture(): Event
    {
        $owner = User::factory()->withVerifiedContact()->create(['status' => UserStatusEnum::CONFIRMED]);
        return Event::factory()->create([
            'organizer_actor_id' => app(CurrentActorResolver::class)->resolve($owner, null)->id,
            'status' => EventStatusEnum::PUBLISHED, 'visibility' => EventVisibilityEnum::PUBLIC,
            'starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addHours(2),
            'discussion_enabled' => true, 'is_paid' => false, 'max_participants' => 10,
        ]);
    }

    private function stage(Event $event, array $data): ContextualActionIntent
    {
        $response = $this->postJson(route('contextual.event.stage', $event->routeIdentifier()), $data)->assertCreated();
        return ContextualActionIntent::query()->where('public_id', basename($response->json('url')))->firstOrFail();
    }

    private function startCode(ContextualActionIntent $intent, string $email): string
    {
        $this->post(route('contextual.contact.start', $intent->public_id), [
            'first_name' => 'Алексей', 'email' => $email, 'privacy_consent' => 1, 'private_profile' => 1,
        ])->assertRedirect(route('contextual.show', ['intent' => $intent->public_id, 'step' => 'code']));
        return Mail::sent(ContactVerificationCodeMail::class)->last()->code;
    }

    public function test_new_guest_question_is_staged_then_created_after_proof_and_sent_only_once(): void
    {
        $event = $this->fixture();
        $count = User::query()->count();
        $intent = $this->stage($event, ['kind' => 'event_question', 'body' => 'Есть свободные места?']);
        $url = route('contextual.show', $intent->public_id);
        $this->get($url)->assertOk()->assertSee('Уже знакомы?')->assertSee('У меня есть аккаунт')->assertSee('Есть свободные места?');
        $this->get($url.'?step=signup')->assertOk()->assertSee('Давай познакомимся!')->assertSee('Назад');
        $this->assertSame($count, User::query()->count());
        $this->assertDatabaseCount('social_wall_entries', 0);
        $code = $this->startCode($intent, 'guest@example.test');
        $this->assertSame($count, User::query()->count());
        $this->assertGuest();
        $this->post(route('contextual.contact.start', $intent->public_id), [
            'first_name' => 'Александр', 'email' => 'guest@example.test', 'privacy_consent' => 1, 'private_profile' => 1,
        ])->assertRedirect(route('contextual.show', ['intent' => $intent->public_id, 'step' => 'code']));
        Mail::assertSent(ContactVerificationCodeMail::class, 1);
        $this->assertSame('Александр', $intent->fresh()->signup['first_name']);
        $this->get($url.'?step=code')->assertOk()->assertSee('guest@example.test')->assertSee('Назад');
        $this->get($url.'?step=signup')->assertOk()->assertSee('guest@example.test')->assertSee('Есть свободные места?');
        $this->post(route('contextual.contact.verify', $intent->public_id), ['code' => $code === '100000' ? '100001' : '100000'])->assertRedirect();
        $this->assertSame(1, Contact::query()->findOrFail($intent->fresh()->contact_id)->verifications()->latest()->first()->attempts_count);
        $this->assertSame($count, User::query()->count());
        $this->post(route('contextual.contact.verify', $intent->public_id), ['code' => $code])->assertRedirect($url);
        $user = User::query()->where('username', 'guest')->firstOrFail();
        $this->assertAuthenticatedAs($user);
        $this->assertSame($count + 1, User::query()->count());
        $this->assertNull($user->password);
        $this->assertNotNull($user->nickname);
        $this->assertSame('Александр', $user->profile->first_name);
        $this->assertTrue($user->primaryEmail()->hasBeenVerified());
        $this->assertFalse($user->primaryEmail()->is_public);
        $this->assertDatabaseCount('social_wall_entries', 0);
        $this->assertDatabaseMissing('event_participants', ['event_id' => $event->id, 'user_id' => $user->id]);
        $this->get($url)->assertOk()->assertSee('data-contextual-auto-submit', false);
        $complete = route('contextual.complete', $intent->public_id);
        $this->post($complete)->assertRedirect($url);
        $this->post($complete)->assertRedirect($url);
        $this->get($url)->assertOk()->assertSee('Сообщение отправлено!');
        $this->assertDatabaseCount('social_wall_entries', 1);
        $this->assertDatabaseHas('social_wall_entries', ['scope_id' => $event->id, 'body' => 'Есть свободные места?', 'actor_user_id' => $user->id]);
        $this->assertDatabaseMissing('event_participants', ['event_id' => $event->id, 'user_id' => $user->id]);
        $this->assertNull($intent->fresh()->payload);
        $this->assertDatabaseMissing('contacts', ['contactable_type' => 'contextual_action_intent']);
        Mail::assertSent(ContextualWelcomeMail::class, 1);
        $mail = Mail::sent(ContextualWelcomeMail::class)->sole();
        $this->get($mail->setupUrl)->assertOk()->assertSee('Установить пароль');
        $this->post($mail->setupUrl, ['password' => 'ExamplePassword123!', 'password_confirmation' => 'ExamplePassword123!'])->assertRedirect();
        $this->get($mail->setupUrl)->assertGone();
        $this->assertNotNull($user->fresh()->password);
    }

    public function test_existing_identity_no_duplicate_and_no_welcome_after_login(): void
    {
        $event = $this->fixture();
        $existing = User::factory()->withVerifiedContact()->create(['status' => UserStatusEnum::CONFIRMED, 'username' => 'existing-contextual-user', 'password' => 'ExamplePassword123!']);
        $count = User::query()->count();
        $intent = $this->stage($event, ['kind' => 'event_rsvp', 'status' => 'tentative']);
        $code = $this->startCode($intent, $existing->primaryEmail()->value);
        $this->post(route('contextual.contact.verify', $intent->public_id), ['code' => $code])
            ->assertRedirect(route('contextual.show', ['intent' => $intent->public_id, 'step' => 'login']));
        $this->assertGuest();
        $this->assertSame($count, User::query()->count());
        $this->assertDatabaseMissing('event_participants', ['event_id' => $event->id, 'user_id' => $existing->id]);
        $this->post(route('auth.login'), [
            'login' => $existing->username, 'password' => 'ExamplePassword123!',
            'redirect_to' => route('contextual.show', $intent->public_id),
        ])->assertRedirect(route('contextual.show', $intent->public_id));
        $this->assertAuthenticatedAs($existing);
        $this->post(route('contextual.complete', $intent->public_id))->assertRedirect();
        $this->assertDatabaseHas('event_participants', ['event_id' => $event->id, 'user_id' => $existing->id, 'status' => 'tentative']);
        Mail::assertNotSent(ContextualWelcomeMail::class);
    }

    public function test_independent_intents_and_network_retries_do_not_replace_or_duplicate_actions(): void
    {
        $event = $this->fixture();
        $requestId = (string) \Illuminate\Support\Str::uuid();
        $payload = ['kind' => 'event_question', 'body' => 'Первый вопрос', 'client_request_id' => $requestId];
        $first = $this->stage($event, $payload);
        $this->assertSame($first->id, $this->stage($event, $payload)->id);
        $second = $this->stage($event, ['kind' => 'event_rsvp', 'status' => 'confirmed']);
        $this->assertNotSame($first->id, $second->id);
        $this->assertNull($first->fresh()->cancelled_at);
        $secret = session('contextual_action.browser');
        $this->withSession(['contextual_action.browser' => 'different-browser'])
            ->get(route('contextual.show', $first->public_id))->assertNotFound();
        $this->withSession(['contextual_action.browser' => $secret]);
        $user = User::factory()->withVerifiedContact()->create(['status' => UserStatusEnum::CONFIRMED]);
        $this->actingAs($user)->post(route('contextual.complete', $first->public_id))->assertRedirect();
        $this->post(route('contextual.complete', $first->public_id))->assertRedirect();
        $this->assertDatabaseCount('social_wall_entries', 1);
        $entry = $this->postJson(route('events.wall.store', $event->routeIdentifier()), [
            'question' => true, 'body' => 'Второй вопрос', 'client_request_id' => (string) \Illuminate\Support\Str::uuid(),
        ])->assertCreated()->assertJsonPath('entry.can_edit', true)->json('entry');
        $this->patchJson($entry['edit_url'], ['body' => 'Уточнение', 'version' => 1])->assertOk();
        $this->assertDatabaseMissing('event_participants', ['event_id' => $event->id, 'user_id' => $user->id]);
    }

    public function test_unverified_contact_cannot_execute_and_cancelled_intent_never_executes(): void
    {
        $event = $this->fixture();
        $user = User::factory()->create(['status' => UserStatusEnum::UNCONFIRMED]);
        $this->actingAs($user);
        $intent = $this->stage($event, ['kind' => 'event_rsvp', 'status' => 'confirmed']);
        $url = route('contextual.complete', $intent->public_id);
        $this->post($url)->assertForbidden();
        $this->patchJson(route('events.participation', $event->routeIdentifier()), ['status' => 'confirmed'])->assertForbidden();
        $this->postJson(route('events.wall.store', $event->routeIdentifier()), [
            'question' => true, 'body' => 'test', 'client_request_id' => (string) \Illuminate\Support\Str::uuid(),
        ])->assertForbidden();
        $this->get(route('contextual.show', $intent->public_id))->assertOk()->assertSee('Подтверди контакт');
        $this->post(route('contextual.cancel', $intent->public_id))->assertRedirect();
        $this->post($url)->assertGone();
        $this->assertDatabaseMissing('event_participants', ['event_id' => $event->id, 'user_id' => $user->id]);
        $event->forceFill(['visibility' => EventVisibilityEnum::PRIVATE])->save();
        $this->postJson(route('contextual.event.stage', $event->routeIdentifier()), ['kind' => 'event_question','body' => 'test'])->assertNotFound();
    }
}
