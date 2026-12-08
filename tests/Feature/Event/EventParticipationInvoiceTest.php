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
