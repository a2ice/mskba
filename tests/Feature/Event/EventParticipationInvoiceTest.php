<?php

namespace Tests\Feature\Event;

use App\Modules\Event\Application\Services\EventParticipationInvoiceService;
use App\Modules\Event\Domain\Enums\EventParticipationInvoiceStatusEnum as Status;
use App\Modules\Event\Domain\Enums\EventStatusEnum;
use App\Modules\Event\Domain\Enums\EventTypeEnum;
use App\Modules\Event\Domain\Enums\EventVisibilityEnum;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Event\Domain\Models\EventParticipationInvoice;
use App\Modules\Identity\Application\Services\CurrentActorResolver;
use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Invitation\Application\Services\EventParticipationInvitationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class EventParticipationInvoiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_isolated_invoice_studio_uses_fixture_components(): void
    {
        foreach (['normal', 'reissue', 'preview'] as $state) {
            $html = view('ui-studio.cases.event-participation-invoices', ['state' => $state])->render();
            $this->assertStringContainsString('Счета за участие', $html);
            $this->assertStringNotContainsString('/participation-invoices/apply', $html);
        }
    }

    public function test_batch_preview_templates_replacement_and_paid_history(): void
    {
        config()->set('features.invitations.event_participation', true);
        config()->set('features.invitations.event_trust_recording', false);
        $owner = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
        $first = User::factory()->create(['status' => UserStatusEnum::CONFIRMED, 'nickname' => 'First player']);
        $second = User::factory()->create(['status' => UserStatusEnum::CONFIRMED, 'nickname' => 'Second player']);
        $outsider = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
        $actor = app(CurrentActorResolver::class)->resolve($owner, null);
        $event = Event::factory()->create([
            'organizer_actor_id' => $actor->id, 'type' => EventTypeEnum::TRAINING,
            'status' => EventStatusEnum::PUBLISHED, 'visibility' => EventVisibilityEnum::PRIVATE,
            'title' => 'Training batch', 'starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addHours(2),
            'is_paid' => true, 'participant_cost_minor' => 130000, 'max_participants' => 10,
        ])->refresh();
        $invitations = app(EventParticipationInvitationService::class);
        [$one] = $invitations->issue($event, $owner, $first);
        $invitations->accept($one, $first, false, $invitations->participationTerms($event)['version']);
        $event->update(['participant_cost_minor' => 150000]);
        [$two] = $invitations->issue($event, $owner, $second);
        $invitations->accept($two, $second, false, $invitations->participationTerms($event->fresh())['version']);
        $service = app(EventParticipationInvoiceService::class);
        $url = route('events.participation-invoices.index', $event->routeIdentifier());
        $preview = route('events.participation-invoices.preview', $event->routeIdentifier());
        $apply = route('events.participation-invoices.apply', $event->routeIdentifier());
        $payload = ['payer_ids' => [$first->id, $second->id], 'mode' => 'issue',
            'title' => 'Invoice {event}', 'description' => 'For {participant}: {amount}',
            'payment_instructions' => 'Bank transfer', 'save_name' => 'Training invoice'];
        $this->actingAs($outsider)->post($preview, $payload)->assertForbidden();
        $this->actingAs($owner)->post($preview, [...$payload, 'payer_ids' => [$outsider->id]])->assertConflict();
        $this->get($url)->assertOk()->assertSee('Выставить счета');
        $this->post($preview, $payload)->assertOk()->assertSee('For First player: 1 300,00')
            ->assertSee('For Second player: 1 500,00')->assertSee('Bank transfer');
        $this->assertDatabaseCount('event_participation_invoices', 0);
        $this->assertDatabaseCount('event_participation_invoice_templates', 0);
        $this->get($url.'?edit_preview=1')->assertOk()->assertSee('For {participant}: {amount}');
        $key = session('event_invoice_batch_preview.key');
        $this->post($apply, ['preview_key' => $key])->assertRedirect($url);
        $this->post($apply, ['preview_key' => $key])->assertConflict();
        $this->assertDatabaseCount('event_participation_invoices', 2);
        $template = \App\Modules\Event\Domain\Models\EventParticipationInvoiceTemplate::query()->sole();
        $this->assertSame($owner->id, (int) $template->owner_user_id);
        $this->get($url.'?template='.$template->id)->assertOk()->assertSee('For {participant}: {amount}');
        $old = EventParticipationInvoice::query()->where('payer_user_id', $first->id)->sole();
        $paid = EventParticipationInvoice::query()->where('payer_user_id', $second->id)->sole();
        $service->settle($event, $actor, $paid->public_id, Status::PAID);
        $reissue = [...$payload, 'mode' => 'reissue', 'description' => 'Updated {participant} {amount}', 'save_name' => null];
        $this->post($preview, [...$reissue, 'cancel_previous' => '0'])->assertOk()->assertSee('Прежний счёт остаётся действующим');
        $this->post($apply, ['preview_key' => session('event_invoice_batch_preview.key')])->assertRedirect($url);
        $this->assertDatabaseCount('event_participation_invoices', 2);
        $this->post($preview, [...$reissue, 'cancel_previous' => '1'])->assertOk()->assertSee('Будет заменён')->assertSee('Уже оплачен');
        $this->post($apply, ['preview_key' => session('event_invoice_batch_preview.key')])->assertRedirect($url);
        $this->assertSame(Status::VOID, $old->fresh()->status);
        $this->assertSame(Status::PAID, $paid->fresh()->status);
        $new = EventParticipationInvoice::query()->where('payer_user_id', $first->id)->where('status', 'issued')->sole();
        $this->assertSame($old->id, $new->terms_snapshot['replaces_invoice_id']);
        $this->assertSame('Updated First player 1 300,00 ₽', $new->terms_snapshot['document']['description']);
        $this->assertSame(130000, $new->amount_minor);
        $this->assertSame(2, $service->overview($event)['count']);
        $this->assertSame(1, $service->overview($event)['void_count']);
        $this->post($preview, [...$reissue, 'cancel_previous' => '1'])->assertOk();
        $key = session('event_invoice_batch_preview.key');
        $service->settle($event, $actor, $new->public_id, Status::PAID);
        $this->post($apply, ['preview_key' => $key])->assertConflict();
        $this->assertSame(Status::PAID, $new->fresh()->status);
        $this->assertDatabaseCount('event_participation_invoices', 3);
        $this->actingAs($first)->get($url)->assertOk()->assertSee('Updated First player')->assertDontSee('Second player')->assertDontSee('Training invoice');
        $this->assertDatabaseCount('wallet_operations', 0);
        $this->assertDatabaseCount('venue_booking_payment_attempts', 0);
    }

    public function test_external_invoice_is_scoped_idempotent_and_independent_of_wallet_and_rent(): void
    {
        config()->set('features.invitations.event_participation', true);
        $owner = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
        $payer = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
        $outsider = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
        $actor = app(CurrentActorResolver::class)->resolve($owner, null);
        $event = Event::factory()->create([
            'organizer_actor_id' => $actor->id, 'type' => EventTypeEnum::TRAINING,
            'status' => EventStatusEnum::PUBLISHED, 'visibility' => EventVisibilityEnum::PRIVATE,
            'starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addHours(2),
            'is_paid' => true, 'participant_cost_minor' => 130000, 'max_participants' => 10,
        ]);
        $event->refresh();
        $invitations = app(EventParticipationInvitationService::class);
        [$record] = $invitations->issue($event, $owner, $payer);
        $invitations->accept($record, $payer, false, $invitations->participationTerms($event)['version']);
        $event->update(['participant_cost_minor' => 150000]);
        $service = app(EventParticipationInvoiceService::class);
        $index = route('events.participation-invoices.index', $event->routeIdentifier());
        $store = route('events.participation-invoices.store', $event->routeIdentifier());
        $this->actingAs($outsider)->get($index)->assertNotFound();
        $this->post($store, ['payer_user_id' => $payer->id])->assertForbidden();
        $this->actingAs($owner)->get($index)->assertOk();
        $this->post($store, ['payer_user_id' => $outsider->id])->assertStatus(409);
        $this->post($store, ['payer_user_id' => $payer->id])->assertRedirect();
        $invoice = EventParticipationInvoice::query()->sole();
        $this->assertSame(130000, $invoice->amount_minor);
        $this->assertSame(Status::ISSUED, $invoice->status);
        $this->assertSame($invoice->id, $service->issue($event, $actor, $payer)->id);
        $this->assertDatabaseCount('event_participation_invoices', 1);
        $settle = route('events.participation-invoices.settle', [$event->routeIdentifier(), $invoice->public_id]);
        $this->actingAs($payer)->get($index)->assertOk()->assertSee('1 300,00');
        $this->post($settle, ['decision' => 'paid', 'received' => '1'])->assertForbidden();
        $this->actingAs($owner)->postJson($settle, ['decision' => 'paid'])->assertUnprocessable();
        $this->post($settle, ['decision' => 'paid', 'received' => '1', 'note' => 'Перевод получен'])->assertRedirect();
        $invoice->refresh();
        $this->assertSame(Status::PAID, $invoice->status);
        $this->assertSame('external_manual', $invoice->settlement_basis);
        $this->assertSame($actor->id, (int) $invoice->settled_by_actor_id);
        $this->assertSame('Перевод получен', $invoice->settlement_note);
        $this->post($settle, ['decision' => 'paid', 'received' => '1'])->assertRedirect();
        $this->post($settle, ['decision' => 'void', 'note' => 'Попытка удалить оплату'])->assertStatus(409);
        $this->assertSame(Status::PAID, $invoice->fresh()->status);
        $this->assertDatabaseCount('wallet_operations', 0);
        $this->assertDatabaseCount('venue_booking_payment_attempts', 0);
        $this->assertDatabaseHas('event_participants', ['event_id' => $event->id, 'user_id' => $payer->id, 'status' => 'confirmed']);
    }
}
