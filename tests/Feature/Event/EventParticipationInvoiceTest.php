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

    public function test_actual_cost_recalculation_preserves_paid_history_and_replaces_unpaid_and_issues_late_player(): void
    {
        config()->set('features.invitations.event_participation', true);
        $owner = User::factory()->create(['status'=>UserStatusEnum::CONFIRMED]);
        $players = User::factory()->count(4)->create(['status'=>UserStatusEnum::CONFIRMED]);
        $actor = app(CurrentActorResolver::class)->resolve($owner,null);
        $event = Event::factory()->create([
            'organizer_actor_id'=>$actor->id,'type'=>EventTypeEnum::TRAINING,
            'status'=>EventStatusEnum::PUBLISHED,'visibility'=>EventVisibilityEnum::PRIVATE,
            'starts_at'=>now()->addDay(),'ends_at'=>now()->addDay()->addHours(2),
            'is_paid'=>true,'participant_cost_minor'=>130000,'participant_cost_auto'=>true,
            'total_cost_minor'=>300001,'max_participants'=>10,
        ])->refresh();
        $invitations = app(EventParticipationInvitationService::class);
        $service = app(EventParticipationInvoiceService::class);
        $adjustments = \App\Modules\Event\Domain\Models\EventParticipationInvoiceAdjustment::class;
        foreach ($players->take(2) as $player) {
            [$invite] = $invitations->issue($event,$owner,$player);
            $invitations->accept($invite,$player,false,$invitations->participationTerms($event)['version']);
        }
        $paid = $service->issue($event,$actor,$players[0]);
        $unpaid = $service->issue($event,$actor,$players[1]);
        $service->settle($event,$actor,$paid->public_id,Status::PAID);
        $template = \App\Modules\Event\Application\Services\EventParticipationInvoiceComposer::defaults();
        $ids = $players->take(2)->pluck('id')->all();
        $this->assertHttp(409,fn ()=>$service->previewBatch($event,$actor,$ids,$template,'recalculate',true,null));
        $event->update(['starts_at'=>now()->subHours(3),'ends_at'=>now()->subHour()]);
        [$late] = $invitations->issue($event,$owner,$players[2]);
        $invitations->accept($late,$players[2],false,$invitations->participationTerms($event)['version']);
        $this->assertDatabaseCount('event_participation_invoices',2);
        $ids = $players->take(3)->pluck('id')->all();
        $plan = $service->previewBatch($event,$actor,$ids,$template,'recalculate',true,null);
        $allocation = $plan['allocation'];
        $this->assertSame(300001,array_sum($allocation['shares']));
        $this->assertSame(100001,$allocation['shares'][$players[0]->id]);
        $this->assertSame(100000,$allocation['shares'][$players[1]->id]);
        $this->assertSame(['adjust','replace','issue'],array_column($plan['rows'],'action'));
        $this->assertSame(-29999,$plan['rows'][0]['calculation']['delta_minor']);
        $this->assertDatabaseCount('event_participation_invoice_adjustments',0);
        // A newly confirmed fourth player invalidates the previously reviewed allocation.
        [$fourth] = $invitations->issue($event,$owner,$players[3]);
        $invitations->accept($fourth,$players[3],false,$invitations->participationTerms($event)['version']);
        $this->assertHttp(409,fn ()=>$service->applyBatch($event,$actor,$plan));
        $this->assertDatabaseCount('event_participation_invoices',2);
        $ids = $players->pluck('id')->all();
        $plan = $service->previewBatch($event,$actor,$ids,$template,'recalculate',true,null);
        $result = $service->applyBatch($event,$actor,$plan);
        $this->assertSame(['issued'=>2,'replaced'=>1,'skipped'=>0,'adjusted'=>1,'adjustments_voided'=>0],$result);
        $this->assertSame(Status::PAID,$paid->fresh()->status);
        $this->assertSame(130000,$paid->fresh()->amount_minor);
        $this->assertSame(Status::VOID,$unpaid->fresh()->status);
        $credit = $adjustments::query()->sole();
        $this->assertSame(-54999,$credit->delta_minor);
        $this->assertSame(75001,$credit->target_minor);
        $this->assertSame('pending',$credit->status);
        $this->assertSame(75000,EventParticipationInvoice::query()->where('payer_user_id',$players[2]->id)->sole()->amount_minor);
        $this->assertSame(130000,$event->fresh()->participant_cost_minor);
        $again = $service->previewBatch($event,$actor,$ids,$template,'recalculate',true,null);
        $this->assertSame(['skip_adjustment_exists','skip_balanced','skip_balanced','skip_balanced'],array_column($again['rows'],'action'));
        $service->applyBatch($event,$actor,$again);
        $this->assertDatabaseCount('event_participation_invoice_adjustments',1);
        $this->assertDatabaseCount('event_participation_invoices',5);
        // Settled refund is included in the net paid amount for a later calculation.
        $service->settleAdjustment($event,$actor,$credit->public_id,'settled','Возврат переведён');
        $this->assertSame('settled',$credit->fresh()->status);
        $event->update(['total_cost_minor'=>400001]);
        $topup = $service->previewBatch($event,$actor,[$players[0]->id],$template,'recalculate',true,null);
        $this->assertSame(25000,$topup['rows'][0]['calculation']['delta_minor']);
        $service->applyBatch($event,$actor,$topup);
        $debit = $adjustments::query()->where('status','pending')->sole();
        $this->assertSame(25000,$debit->delta_minor);
        $event->update(['total_cost_minor'=>300001]);
        $void = $service->previewBatch($event,$actor,[$players[0]->id],$template,'recalculate',true,null);
        $this->assertSame('void_adjustment',$void['rows'][0]['action']);
        $service->applyBatch($event,$actor,$void);
        $this->assertSame('void',$debit->fresh()->status);
        $event->update(['participant_cost_auto'=>false]);
        $this->assertHttp(409,fn ()=>$service->previewBatch($event,$actor,$ids,$template,'recalculate',true,null));
        $reissue = $service->previewBatch($event,$actor,[$players[1]->id],$template,'reissue',true,null);
        $this->assertSame(75000,$reissue['rows'][0]['terms']['amount_minor']);
        $this->assertDatabaseCount('wallet_operations',0);
        $this->assertDatabaseCount('venue_booking_payment_attempts',0);
    }

    public function test_recalculation_http_preview_and_external_adjustment_settlement_after_closure(): void
    {
        config()->set('features.invitations.event_participation',true);
        $owner = User::factory()->create(['status'=>UserStatusEnum::CONFIRMED]);
        $first = User::factory()->create(['status'=>UserStatusEnum::CONFIRMED,'nickname'=>'Paid player']);
        $late = User::factory()->create(['status'=>UserStatusEnum::CONFIRMED,'nickname'=>'Late player']);
        $outsider = User::factory()->create(['status'=>UserStatusEnum::CONFIRMED]);
        $actor = app(CurrentActorResolver::class)->resolve($owner,null);
        $event = Event::factory()->create([
            'organizer_actor_id'=>$actor->id,'type'=>EventTypeEnum::TRAINING,
            'status'=>EventStatusEnum::PUBLISHED,'visibility'=>EventVisibilityEnum::PRIVATE,
            'starts_at'=>now()->subHours(3),'ends_at'=>now()->subHour(),
            'is_paid'=>true,'participant_cost_minor'=>130000,'participant_cost_auto'=>true,
            'total_cost_minor'=>200000,'max_participants'=>10,
        ])->refresh();
        $service = app(EventParticipationInvoiceService::class);
        $invitations = app(EventParticipationInvitationService::class);
        foreach ([$first,$late] as $payer) {
            [$record] = $invitations->issue($event,$owner,$payer);
            $invitations->accept($record,$payer,false,$invitations->participationTerms($event)['version']);
        }
        $paid = $service->issue($event,$actor,$first);
        $service->settle($event,$actor,$paid->public_id,Status::PAID);
        $index = route('events.participation-invoices.index',$event->routeIdentifier());
        $preview = route('events.participation-invoices.preview',$event->routeIdentifier());
        $apply = route('events.participation-invoices.apply',$event->routeIdentifier());
        app(\App\Modules\Event\Application\UseCases\SetEventClosureHandler::class)->handle($event->routeIdentifier(),$actor,true);
        $event->refresh();
        $this->actingAs($owner)->get($index.'?payer='.$late->id)->assertOk()
            ->assertSee('Late player')->assertSee('Перевыставить все с перерасчётом');
        $this->assertDatabaseCount('event_participation_invoices',1);
        $individualPayload = ['payer_ids'=>[$late->id],'mode'=>'issue','title'=>'Invoice {event}','description'=>'For {participant}: {amount}'];
        $this->post($preview,$individualPayload)->assertOk()->assertSee('For Late player: 1 300,00');
        $this->post($apply,['preview_key'=>session('event_invoice_batch_preview.key')])->assertRedirect($index);
        $individual = EventParticipationInvoice::query()->where('payer_user_id',$late->id)->sole();
        $this->assertSame(130000,$individual->amount_minor);
        $this->get($index.'?mode=recalculate')->assertOk()->assertSee('Перерасчёт по фактическому составу')->assertSee('1 000,00');
        $payload = ['payer_ids'=>[$first->id,$late->id],'mode'=>'recalculate','cancel_previous'=>1,
            'title'=>'Invoice {event}','description'=>'For {participant}: {amount}'];
        $this->actingAs($outsider)->post($preview,$payload)->assertForbidden();
        $this->actingAs($owner)->post($preview,$payload)->assertOk()->assertSee('К возврату')->assertSee('300,00')->assertSee('1 000,00');
        $this->assertDatabaseCount('event_participation_invoices',2);
        $this->post($apply,['preview_key'=>session('event_invoice_batch_preview.key')])->assertRedirect($index);
        $this->assertSame(Status::VOID,$individual->fresh()->status);
        $this->assertSame(100000,EventParticipationInvoice::query()->where('payer_user_id',$late->id)->where('status','issued')->sole()->amount_minor);
        $adjustment = \App\Modules\Event\Domain\Models\EventParticipationInvoiceAdjustment::query()->sole();
        $settle = route('events.participation-invoices.adjustments.settle',[$event->routeIdentifier(),$adjustment->public_id]);
        $this->get($index)->assertOk()->assertSee('Доплаты и возвраты')->assertSee('Ожидает возврата')->assertSee('300,00');
        $this->assertSame(30000,$service->overview($event)['refund_pending']);
        $this->actingAs($late)->get($index)->assertOk()->assertDontSee('Ожидает возврата')->assertDontSee('Paid player');
        $this->actingAs($first)->get($index)->assertOk()->assertSee('Ожидает возврата')->assertDontSee('Late player')->assertDontSee('Подтвердить возврат');
        $this->post($settle,['decision'=>'settled','note'=>'received','confirmed'=>1])->assertForbidden();
        $this->actingAs($owner)->postJson($settle,['decision'=>'settled','note'=>'Возврат отправлен'])->assertUnprocessable();
        $this->post($settle,['decision'=>'settled','note'=>'Возврат отправлен','confirmed'=>1])->assertRedirect($index);
        $this->post($settle,['decision'=>'void','note'=>'Попытка отменить перевод'])->assertConflict();
        $this->assertSame('settled',$adjustment->fresh()->status);
        $this->assertSame(100000,$service->overview($event)['paid']);
        $this->assertSame(0,$service->overview($event)['refund_pending']);
        $this->assertSame(130000,$paid->fresh()->amount_minor);
        $this->assertDatabaseCount('wallet_operations',0);
        $this->assertDatabaseCount('venue_booking_payment_attempts',0);
    }

    private function assertHttp(int $status, callable $call): void
    {
        try {
            $call();
            $this->fail('Expected HTTP '.$status);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $exception) {
            $this->assertSame($status,$exception->getStatusCode());
        }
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
