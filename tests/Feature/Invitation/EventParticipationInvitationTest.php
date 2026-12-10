<?php

namespace Tests\Feature\Invitation;

use App\Modules\Event\Application\UseCases\JoinEventHandler;
use App\Modules\Event\Domain\Enums\EventStatusEnum;
use App\Modules\Event\Domain\Enums\EventTypeEnum;
use App\Modules\Event\Domain\Enums\EventVisibilityEnum;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Identity\Application\Services\CurrentActorResolver;
use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Invitation\Application\Services\EventParticipationInvitationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class EventParticipationInvitationTest extends TestCase
{
    use RefreshDatabase;

    private function user(): User
    {
        return User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
    }

    private function fixture(): array
    {
        config()->set('features.invitations.event_participation', true);
        config()->set('features.invitations.event_trust_recording', false);
        $owner = $this->user();
        $actor = app(CurrentActorResolver::class)->resolve($owner, null);
        $event = Event::factory()->create([
            'organizer_actor_id' => $actor->id, 'type' => EventTypeEnum::TRAINING,
            'status' => EventStatusEnum::PUBLISHED, 'visibility' => EventVisibilityEnum::PUBLIC,
            'starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addHours(2),
            'is_paid' => false, 'participant_cost_minor' => 0, 'max_participants' => 1,
        ]);

        return [$event, $owner, app(EventParticipationInvitationService::class)];
    }

    public function test_addressed_invitation_json_creation_rejects_duplicate_without_redirect(): void
    {
        [$event, $owner] = $this->fixture();
        $recipient = $this->user();
        $recipient->forceFill(['personal_data_distribution_required_at' => null])->save();
        foreach (['discoverability', 'group_invitations'] as $type) {
            $recipient->privacySettings()->updateOrCreate(['type' => $type], ['visibility' => 'everyone']);
        }

        $store = route('events.participation-invitations.store', $event->routeIdentifier());
        $payload = ['user_id' => $recipient->id, 'days' => 7];
        $response = $this->actingAs($owner)->postJson($store, $payload)
            ->assertCreated()->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertJsonPath('message', 'Приглашение отправлено.');
        $record = \App\Modules\Invitation\Domain\Models\AccountInvitation::query()->eventParticipation()
            ->where('scope_id', $event->id)->sole();
        $response->assertJsonPath('invitation_id', $record->public_id);
        $this->assertSame($recipient->id, (int) $record->recipient_user_id);
        $this->postJson($store, $payload)->assertConflict();
        $this->assertSame(1, \App\Modules\Invitation\Domain\Models\AccountInvitation::query()
            ->eventParticipation()->where('scope_id', $event->id)->count());
    }

    public function test_confirmed_invitee_can_invite_friend_without_management_permissions(): void
    {
        [$event, $owner, $service] = $this->fixture();
        $event->update(['max_participants' => 4]);
        $player = $this->user();
        $friend = $this->user();
        $outsider = $this->user();
        [$invitation] = $service->issue($event, $owner, $player);
        $url = route('account.invitations.show', $invitation->public_id);
        $workspace = route('events.participation-invitations.index', $event->routeIdentifier());
        $this->actingAs($player)->get($url)->assertOk()->assertDontSee('Пригласить друга');
        $this->get($workspace)->assertForbidden();
        $service->accept($invitation, $player);
        $this->get($url)->assertOk()->assertSee('Пригласить друга');
        $this->get($workspace)->assertOk()->assertSee('Пригласить друга');
        $this->assertFalse($service->canIssue($event, $player));
        $this->get(route('events.edit', $event->routeIdentifier()))->assertForbidden();
        $this->actingAs($outsider)->get($workspace)->assertForbidden();
        [$forwarded, $token] = $service->issue($event, $player, $friend);
        $this->assertSame($player->id, $forwarded->created_by_user_id);
        $this->assertSame('participant', $forwarded->events()->where('event', 'created')->sole()->details['issuer_mode']);
        $this->assertNotNull($service->externalContext($forwarded));
        $service->accept($forwarded, $friend);
        $this->assertSame('completed', $forwarded->fresh()->status);
        $this->assertTrue($service->canInviteFriend($event->fresh(), $friend));
        $event->update(['max_participants' => app(\App\Modules\Event\Application\Services\EventIdentityParticipationService::class)->confirmedIdentityCount($event->fresh()) + 1]);
        [$single, $singleToken] = $service->issue($event, $friend);
        $service->respondExternal($singleToken, $outsider, 'accept');
        $this->assertFalse($service->canInviteFriend($event->fresh(), $player));
        $this->actingAs($player)->get($url)->assertOk()->assertDontSee('Пригласить друга');
        $this->assertHttp(409, fn () => $service->issue($event, $player));
        $this->assertDatabaseCount('event_participation_invoices', 0);
    }

    public function test_private_friend_policy_and_current_participation_are_rechecked(): void
    {
        [$event, $owner, $service] = $this->fixture();
        $event->update(['max_participants' => 4, 'visibility' => EventVisibilityEnum::PRIVATE,
            'is_paid' => true, 'participant_cost_minor' => 130000]);
        $player = $this->user();
        $friend = $this->user();
        [$record] = $service->issue($event, $owner, $player);
        $service->accept($record, $player, false, $service->participationTerms($event->fresh())['version']);
        $url = route('account.invitations.show', $record->public_id);
        $this->actingAs($player)->get($url)->assertOk()->assertDontSee('Пригласить друга');
        $this->assertHttp(403, fn () => $service->issue($event, $player, $friend));
        $event->update(['participant_invitation_policy' => 'allow']);
        $this->get($url)->assertOk()->assertSee('Пригласить друга');
        [$forwarded] = $service->issue($event, $player, $friend);
        $event->update(['participant_invitation_policy' => 'deny']);
        $this->get($url)->assertOk()->assertDontSee('Пригласить друга');
        $this->assertHttp(403, fn () => $service->accept($forwarded, $friend, false, $service->participationTerms($event->fresh())['version']));
        $this->assertNull($forwarded->fresh()->accepted_user_id);
        $event->update(['participant_invitation_policy' => 'allow']);
        $event->increment('participation_confirmation_version');
        $this->get($url)->assertOk()->assertDontSee('Пригласить друга');
        $this->assertHttp(403, fn () => $service->accept($forwarded, $friend, false, $service->participationTerms($event->fresh())['version']));
        $service->reconfirm($record->fresh(), $player, $event->fresh()->participation_confirmation_version, $service->participationTerms($event->fresh())['version']);
        $this->assertTrue($service->canInviteFriend($event->fresh(), $player));
        try {
            $service->accept($forwarded, $friend);
            $this->fail('Friend must agree to the paid participation terms.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('cost_terms_version', $exception->errors());
        }
        $service->accept($forwarded, $friend, false, $service->participationTerms($event->fresh())['version']);
        $this->assertSame('completed', $forwarded->fresh()->status);
    }

    public function test_link_workspace_creates_and_reveals_only_own_links_and_revokes_them(): void
    {
        [$event, $owner, $service] = $this->fixture();
        $outsider = $this->user();
        $index = route('events.participation-invitations.index', $event->routeIdentifier());
        $store = route('events.participation-invitations.store', $event->routeIdentifier());
        $this->actingAs($outsider)->postJson($store, ['external'=>true,'link_type'=>'shared','expiry_unit'=>'until_closed'])->assertForbidden();
        $this->actingAs($owner)->postJson($store, ['external'=>true,'link_type'=>'shared','expiry_unit'=>'hours','days'=>721])->assertUnprocessable();
        $response = $this->postJson($store, ['external'=>true,'link_type'=>'shared','expiry_unit'=>'until_closed'])->assertCreated()->assertJsonPath('type','shared');
        $source = \App\Modules\Invitation\Domain\Models\EventInvitationLink::query()->sole();
        $url = route('event-shared-invitations.show', $source->token_ciphertext);
        $response->assertJsonPath('url',$url)->assertHeader('Referrer-Policy','no-referrer');
        $this->assertNull($source->expires_at);
        $individual = $this->postJson($store, ['external'=>true,'link_type'=>'individual','expiry_unit'=>'hours','days'=>2])->assertCreated();
        $record = \App\Modules\Invitation\Domain\Models\AccountInvitation::query()->sole();
        $individual->assertJsonPath('url',route('event-invitations.show',$record->token_ciphertext));
        $this->get($index)->assertOk()->assertSee('Ссылки на приглашение')->assertSee($url)->assertSee('data-invite-show-qr',false);
        $this->getJson($index)->assertOk()->assertDontSee($source->token_ciphertext);
        $revoke = route('events.participation-invitations.links.revoke', [$event->routeIdentifier(),'shared',$source->id]);
        $this->actingAs($outsider)->post($revoke)->assertForbidden();
        $this->actingAs($owner)->post($revoke)->assertRedirect($index);
        $this->assertNotNull($source->fresh()->revoked_at);
        $this->get($index)->assertOk()->assertDontSee($url)->assertSee('Отозвана');
        $this->post(route('events.participation-invitations.links.revoke', [$event->routeIdentifier(),'individual',$record->id]))->assertRedirect($index);
        $this->assertSame('revoked',$record->fresh()->status);
    }

    public function test_shared_http_entry_does_not_issue_on_get_and_deduplicates_explicit_post(): void
    {
        [$event, $owner, $service] = $this->fixture();
        $source = $service->createSharedLink($event, $owner, 'until_closed', 0);
        $entry = route('event-shared-invitations.show',$source->token_ciphertext);
        $continue = route('event-shared-invitations.continue');
        $begin = route('event-shared-invitations.begin');
        $this->get($entry)->assertRedirect($continue)->assertHeader('Referrer-Policy','no-referrer');
        $this->get($continue)->assertOk()->assertSee('Открыть приглашение')->assertDontSee($source->token_ciphertext);
        $this->assertDatabaseCount('account_invitations',0);
        $this->post($begin,['source_id'=>$source->id+1])->assertConflict();
        $this->post($begin,['source_id'=>$source->id])->assertRedirect(route('event-invitations.continue'));
        $child = $source->invitations()->sole();
        $this->assertNull($child->recipient_user_id);
        $this->post($begin,['source_id'=>$source->id])->assertRedirect(route('event-invitations.continue'));
        $this->assertSame(1,$source->invitations()->count());
        $this->get(route('event-invitations.continue'))->assertOk();
        $this->actingAs($owner)->post($begin,['source_id'=>$source->id])->assertRedirect(route('events.show',$event->routeIdentifier()));
        $this->assertSame(1,$source->invitations()->count());
        $service->revokeSharedLink($source,$owner);
        $this->get($continue)->assertOk()->assertSee('Приглашение больше не действует');
        $this->post($begin,['source_id'=>$source->id])->assertGone();
    }

    public function test_shared_guest_continuation_is_reused_after_login_and_across_browser_sessions(): void
    {
        [$event, $owner, $service] = $this->fixture();
        $player = $this->user();
        $other = $this->user();
        $source = $service->createSharedLink($event, $owner, 'until_closed', 0);
        $entry = route('event-shared-invitations.show', $source->token_ciphertext);
        $continue = route('event-shared-invitations.continue');
        $begin = route('event-shared-invitations.begin');
        $individual = route('event-invitations.continue');
        $this->get($entry)->assertRedirect($continue);
        $this->get($continue)->assertOk()->assertSee('data-shared-invitation-state="guest"', false);
        $this->post($begin, ['source_id'=>$source->id])->assertRedirect($individual);
        $child = $source->invitations()->sole();
        $this->assertNull($child->source_viewer_user_id);
        $this->actingAs($player)->get($individual)->assertOk();
        $child->refresh();
        $this->assertSame($player->id, $child->source_viewer_user_id);
        $this->assertNull($child->recipient_user_id);
        $this->assertNull($child->accepted_user_id);
        $this->assertDatabaseMissing('event_participants',['event_id'=>$event->id,'user_id'=>$player->id]);
        // A new browser has no guest identifier or saved individual token.
        $this->withSession(['event_shared_visitor'=>null,'account_invitation_token'=>null]);
        $this->get($entry)->assertRedirect($continue);
        $this->get($continue)->assertOk()->assertSee('data-shared-invitation-state="resume"',false);
        $this->post($begin,['source_id'=>$source->id])->assertRedirect($individual);
        $this->assertSame(1,$source->invitations()->count());
        $this->assertSame($child->token_ciphertext,session('account_invitation_token'));
        $this->actingAs($other)->get($individual)->assertOk()->assertDontSee($event->title);
        $this->assertHttp(403,fn ()=>$service->respondExternal($child->token_ciphertext,$other,'accept'));
        $this->assertNull($child->fresh()->recipient_user_id);
        $this->actingAs($player);
        $this->assertSame('completed',$service->respondExternal($child->token_ciphertext,$player,'accept')->status);
        $this->get($continue)->assertOk()->assertSee('data-shared-invitation-state="event"',false);
        $this->post($begin,['source_id'=>$source->id])->assertRedirect(route('events.show',$event->routeIdentifier()));
        $this->assertSame(1,$source->invitations()->count());
    }

    public function test_two_guest_browsers_merge_into_existing_shared_child_without_claiming_recipient(): void
    {
        [$event, $owner, $service] = $this->fixture();
        $player = $this->user();
        $source = $service->createSharedLink($event,$owner,'days',7);
        $guestA = hash('sha256','guest:a');
        $guestB = hash('sha256','guest:b');
        [$first] = $service->openSharedLink($source,$guestA);
        [$duplicate] = $service->openSharedLink($source,$guestB);
        $chosen = $service->resumeSharedAccount($first,$player,$guestA);
        $this->assertSame($first->id,$chosen->id);
        $resumed = $service->resumeSharedAccount($duplicate,$player,$guestB);
        $this->assertSame($first->id,$resumed->id);
        $this->assertSame('revoked',$duplicate->fresh()->status);
        $this->assertSame('shared_visitor_merged',$duplicate->events()->where('event','revoked')->sole()->details['reason']);
        $this->assertNull($first->fresh()->recipient_user_id);
        [$fromThirdBrowser] = $service->openSharedLink($source,hash('sha256','user:'.$player->id),$player);
        $this->assertSame($first->id,$fromThirdBrowser->id);
        $this->assertSame(2,$source->invitations()->count());
    }

    public function test_shared_entry_routes_existing_addressed_invitation_and_declined_receipt(): void
    {
        [$event, $owner, $service] = $this->fixture();
        $player = $this->user();
        $other = $this->user();
        $source = $service->createSharedLink($event,$owner,'days',7);
        [$addressed] = $service->issue($event,$owner,$player);
        $entry = route('event-shared-invitations.show',$source->token_ciphertext);
        $continue = route('event-shared-invitations.continue');
        $begin = route('event-shared-invitations.begin');
        $this->actingAs($player)->get($entry)->assertRedirect($continue);
        $this->get($continue)->assertOk()->assertSee('data-shared-invitation-state="existing"',false);
        $this->post($begin,['source_id'=>$source->id])->assertRedirect(route('account.invitations.show',$addressed->public_id));
        $this->assertSame(0,$source->invitations()->count());
        $this->actingAs($other)->get($continue)->assertOk()->assertSee('data-shared-invitation-state="new"',false);
        $this->post($begin,['source_id'=>$source->id])->assertRedirect(route('event-invitations.continue'));
        $child = $source->invitations()->sole();
        $this->assertSame($other->id,$child->source_viewer_user_id);
        $this->assertSame('declined',$service->respondExternal($child->token_ciphertext,$other,'decline')->status);
        $this->get($continue)->assertOk()->assertSee('data-shared-invitation-state="receipt"',false);
        $this->post($begin,['source_id'=>$source->id])->assertRedirect(route('account.invitations.show',$child->public_id));
        $this->assertSame(1,$source->invitations()->count());
    }

    public function test_shared_guest_after_login_prefers_existing_addressed_invitation(): void
    {
        [$event,$owner,$service] = $this->fixture();
        $player = $this->user();
        [$addressed] = $service->issue($event,$owner,$player);
        $source = $service->createSharedLink($event,$owner,'days',7);
        $this->get(route('event-shared-invitations.show',$source->token_ciphertext))->assertRedirect();
        $this->post(route('event-shared-invitations.begin'),['source_id'=>$source->id])->assertRedirect();
        $guest = $source->invitations()->sole();
        $this->actingAs($player)->get(route('event-invitations.continue'))->assertRedirect(route('account.invitations.show',$addressed->public_id));
        $this->assertSame('revoked',$guest->fresh()->status);
        $this->assertNull($guest->fresh()->recipient_user_id);
        $this->assertSame('pending',$addressed->fresh()->status);
    }

    public function test_shared_invitation_continuations_are_suppressed_by_account_lifecycle(): void
    {
        [$event,$owner,$service] = $this->fixture();
        $player = $this->user();
        $other = $this->user();
        $source = $service->createSharedLink($event,$owner,'days',7);
        [$child] = $service->openSharedLink($source,hash('sha256','user:'.$player->id),$player);
        [$unrelated] = $service->openSharedLink($source,hash('sha256','user:'.$other->id),$other);
        $boundary = app(\App\Modules\Identity\Application\Services\UserSocialDeletionBoundary::class);
        \Illuminate\Support\Facades\DB::transaction(fn () => $boundary->suppressLocked([$player->id],$player));
        $this->assertSame('revoked',$child->fresh()->status);
        $this->assertSame('pending',$unrelated->fresh()->status);
        $this->assertNull($source->fresh()->revoked_at);
        \Illuminate\Support\Facades\DB::transaction(fn () => $boundary->suppressLocked([$owner->id],$owner));
        $this->assertNotNull($source->fresh()->revoked_at);
        $this->assertSame('revoked',$unrelated->fresh()->status);
        $this->assertNull($service->sharedContext($source->fresh()));
    }

    public function test_history_workspace_live_fragment_respects_ownership_and_closure(): void
    {
        [$event, $owner, $service] = $this->fixture();
        $event->update(['starts_at'=>now()->subHours(3),'ends_at'=>now()->subHour(),'max_participants'=>10]);
        $friend = $this->user();
        $outsider = $this->user();
        [$invite] = $service->issue($event,$owner,$friend);
        $service->accept($invite,$friend);
        $own = $service->createSharedLink($event,$owner,'days',7);
        $foreign = $service->createSharedLink($event,$friend,'days',7);
        $url = route('events.participation-invitations.index',$event->routeIdentifier());
        $live = $url.'?workspace_state=1';
        $this->actingAs($owner)->get($url)->assertOk()
            ->assertSee('data-history-filter="visits"',false)
            ->assertSee('data-history-filter="invitations"',false)
            ->assertSee('data-history-filter="joined"',false)
            ->assertSee('shared-'.$foreign->id)
            ->assertSee($own->token_ciphertext)->assertDontSee($foreign->token_ciphertext);
        $state = $this->getJson($live)->assertOk()->assertJsonPath('can_create',true)->json('html');
        $this->assertStringContainsString('shared-'.$foreign->id,$state);
        $this->assertStringNotContainsString($foreign->token_ciphertext,$state);
        $this->actingAs($friend)->get($url)->assertOk()->assertSee('shared-'.$foreign->id)
            ->assertDontSee('shared-'.$own->id)->assertDontSee($own->token_ciphertext);
        $this->actingAs($outsider)->getJson($live)->assertForbidden();
        $actor = app(CurrentActorResolver::class)->resolve($owner,null);
        app(\App\Modules\Event\Application\UseCases\SetEventClosureHandler::class)->handle($event->routeIdentifier(),$actor,true);
        $this->actingAs($owner)->get($url)->assertOk()->assertSee('История сохранена')
            ->assertDontSee('data-invitation-workspace-composer',false)->assertDontSee($own->token_ciphertext);
        $this->getJson($live)->assertOk()->assertJsonPath('can_create',false);
        $this->postJson(route('events.participation-invitations.store',$event->routeIdentifier()),['external'=>true,'days'=>7])->assertForbidden();
        $this->actingAs($friend)->getJson($live)->assertOk()->assertJsonPath('can_create',false);
    }

    public function test_history_invalidation_is_dispatched_after_commit_and_not_on_rollback(): void
    {
        [$event, $owner, $service] = $this->fixture();
        $broadcast = \App\Modules\Invitation\Infrastructure\Broadcasting\EventInvitationHistoryChanged::class;
        \Illuminate\Support\Facades\Event::fake([$broadcast]);
        \Illuminate\Support\Facades\DB::transaction(function () use ($event,$owner,$service,$broadcast): void {
            $service->createSharedLink($event,$owner,'days',7);
            \Illuminate\Support\Facades\Event::assertNotDispatched($broadcast);
        });
        \Illuminate\Support\Facades\Event::assertDispatched($broadcast, fn ($signal) => $signal->eventId === $event->id && $signal->issuerId === $owner->id);
        \Illuminate\Support\Facades\Event::fake([$broadcast]);
        \Illuminate\Support\Facades\DB::beginTransaction();
        $service->createSharedLink($event,$owner,'days',7);
        \Illuminate\Support\Facades\DB::rollBack();
        \Illuminate\Support\Facades\Event::assertNotDispatched($broadcast);
        $source = \App\Modules\Invitation\Domain\Models\EventInvitationLink::query()->sole();
        $this->get(route('event-shared-invitations.show',$source->token_ciphertext))->assertRedirect();
        $this->get(route('event-shared-invitations.continue'))->assertOk();
        \Illuminate\Support\Facades\Event::assertDispatched($broadcast);
        \Illuminate\Support\Facades\Event::fake([$broadcast]);
        $this->get(route('event-shared-invitations.continue'))->assertOk();
        \Illuminate\Support\Facades\Event::assertNotDispatched($broadcast);
    }

    public function test_history_private_channel_authorization_checks_identity_and_manager_scope(): void
    {
        [$event,$owner,$service] = $this->fixture();
        $event->update(['max_participants'=>10]);
        $friend = $this->user();
        $outsider = $this->user();
        [$invite] = $service->issue($event,$owner,$friend);
        $service->accept($invite,$friend);
        $service->createSharedLink($event,$friend,'days',7);
        $channels = \Illuminate\Support\Facades\Broadcast::getChannels();
        $manager = $channels->get('event-invitation-history.{eventId}.managers');
        $issuer = $channels->get('event-invitation-history.{eventId}.issuer.{issuerId}');
        $this->assertTrue($manager($owner,$event->id));
        $this->assertFalse($manager($friend,$event->id));
        $this->assertFalse($manager($outsider,$event->id));
        $this->assertTrue($issuer($friend,$event->id,$friend->id));
        $this->assertFalse($issuer($outsider,$event->id,$friend->id));
        $this->assertFalse($issuer($friend,$event->id,$owner->id));
        $this->assertFalse($issuer($outsider,$event->id,$outsider->id));
    }

    public function test_history_broadcast_has_only_private_channels_and_invalidation_payload(): void
    {
        [$event,$owner,$service] = $this->fixture();
        $broadcast = new \App\Modules\Invitation\Infrastructure\Broadcasting\EventInvitationHistoryChanged($event->id,$owner->id);
        $this->assertSame(['changed'=>true],$broadcast->broadcastWith());
        $this->assertSame('invitation.history.changed',$broadcast->broadcastAs());
        $this->assertSame([
            'private-event-invitation-history.'.$event->id.'.managers',
            'private-event-invitation-history.'.$event->id.'.issuer.'.$owner->id,
        ],array_map(fn ($channel)=>$channel->name,$broadcast->broadcastOn()));
        $history = app(\App\Modules\Invitation\Application\Services\EventInvitationLinkHistory::class);
        $this->assertTrue($history->canManage($event,$owner));
        $this->assertFalse($history->canManage($event,$this->user()));
        $this->assertTrue($history->canOpenWorkspace($event,$owner));
        $this->assertFalse($history->canOpenWorkspace($event,$this->user()));
    }

    public function test_shared_history_counts_views_issuance_and_confirmed_attendance_separately(): void
    {
        [$event, $owner, $service] = $this->fixture();
        $event->update(['starts_at'=>now()->subHours(3),'ends_at'=>now()->subHour()]);
        $player = $this->user();
        $decliner = $this->user();
        $outsider = $this->user();
        $source = $service->createSharedLink($event,$owner,'until_closed',0);
        $entry = route('event-shared-invitations.show',$source->token_ciphertext);
        $continue = route('event-shared-invitations.continue');
        $begin = route('event-shared-invitations.begin');
        $history = route('events.participation-invitations.links.history',[$event->routeIdentifier(),$source->id]);
        $this->get($entry)->assertRedirect($continue);
        $this->get($continue)->assertOk();
        $this->get($continue)->assertOk();
        $this->assertSame(1,$source->visits()->count());
        $this->assertSame(0,$source->invitations()->count());
        $this->post($begin,['source_id'=>$source->id])->assertRedirect();
        $child = $source->invitations()->sole();
        $this->post(route('event-invitations.begin'),[
            'invitation_form_key'=>app(\App\Modules\Invitation\Presentation\Http\Support\InvitationIntentSession::class)->formKey($child),
            'decision'=>'accept',
        ])->assertRedirect();
        $this->assertNotNull($source->visits()->sole()->started_at);
        $this->actingAs($player)->get(route('event-invitations.continue'))->assertOk();
        $this->assertSame($player->id,$source->visits()->sole()->viewer_user_id);
        $service->respondExternal($child->token_ciphertext,$player,'accept');
        // A separate visitor who declined.
        $this->withSession(['event_shared_visitor'=>null,'event_shared_visit_keys'=>[]]);
        $this->actingAs($decliner)->get($entry)->assertRedirect();
        $this->get($continue)->assertOk();
        $this->post($begin,['source_id'=>$source->id])->assertRedirect();
        $second = $source->invitations()->whereKeyNot($child->id)->sole();
        $service->respondExternal($second->token_ciphertext,$decliner,'decline');
        // Another browser simply views; no invitation is created.
        auth()->logout();
        $this->withSession(['event_shared_visitor'=>null,'event_shared_visit_keys'=>[]]);
        $this->get($entry)->assertRedirect();
        $this->get($continue)->assertOk();
        $this->get($continue)->assertOk();
        $this->assertSame(3,$source->visits()->count());
        $this->assertSame(2,$source->invitations()->count());
        $this->actingAs($outsider)->getJson($history)->assertForbidden();
        $this->actingAs($owner)->getJson($history)->assertOk()->assertHeader('Referrer-Policy','no-referrer')
            ->assertJsonPath('counts.visits',3)->assertJsonPath('counts.invitations',2)->assertJsonPath('counts.joined',1)
            ->assertJsonPath('rows.0.status','joined')->assertJsonPath('rows.1.status','declined')
            ->assertJsonPath('rows.2.status','viewed')->assertJsonPath('rows.2.issued_at',null)
            ->assertJsonPath('rows.0.key',$child->public_id)
            ->assertJsonPath('rows.0.username',$player->username)
            ->assertDontSee($child->token_ciphertext)->assertDontSee($source->token_ciphertext)
            ->assertDontSee($source->visits()->first()->visitor_hash);
        $this->getJson($history.'?filter=invitations')->assertOk()->assertJsonCount(2,'rows')->assertJsonPath('total',2);
        $this->getJson($history.'?filter=joined')->assertOk()->assertJsonCount(1,'rows')->assertJsonPath('rows.0.status','joined');
        $player->privacySettings()->updateOrCreate(['type'=>'profile'],['visibility'=>'nobody']);
        $this->getJson($history.'?filter=joined')->assertOk()->assertJsonPath('rows.0.username',null);
        $actor = app(CurrentActorResolver::class)->resolve($owner,null);
        app(\App\Modules\Event\Application\UseCases\SetEventClosureHandler::class)->handle($event->routeIdentifier(),$actor,true);
        $this->getJson($history)->assertOk()->assertJsonPath('counts.joined',1);
        $this->actingAs($outsider)->getJson($history)->assertForbidden();
    }

    public function test_shared_history_records_actual_registration_without_claiming_invitation(): void
    {
        [$event,$owner,$service] = $this->fixture();
        $source = $service->createSharedLink($event,$owner,'days',7);
        $this->get(route('event-shared-invitations.show',$source->token_ciphertext))->assertRedirect();
        $this->get(route('event-shared-invitations.continue'))->assertOk();
        $this->post(route('event-shared-invitations.begin'),['source_id'=>$source->id])->assertRedirect();
        $child = $source->invitations()->sole();
        $key = app(\App\Modules\Invitation\Presentation\Http\Support\InvitationIntentSession::class)->formKey($child);
        $this->post(route('event-invitations.begin'),['invitation_form_key'=>$key,'decision'=>'accept'])->assertRedirect();
        $this->post(route('event-invitations.register'),[
            'invitation_form_key'=>$key,'username'=>'shared_history_player',
            'first_name'=>'Ivan','password'=>'Secure1!','password_confirmation'=>'Secure1!','privacy_consent'=>'1',
        ])->assertRedirect();
        $user = User::query()->where('username','shared_history_player')->sole();
        $this->assertAuthenticatedAs($user);
        $visit = $source->visits()->sole();
        $this->assertNotNull($visit->started_at);
        $this->assertNotNull($visit->registered_at);
        $this->assertNull($visit->viewer_user_id);
        $this->assertNull($child->fresh()->recipient_user_id);
        $this->assertDatabaseMissing('event_participants',['event_id'=>$event->id,'user_id'=>$user->id]);
        $history = route('events.participation-invitations.links.history',[$event->routeIdentifier(),$source->id]);
        $this->actingAs($owner)->getJson($history)->assertOk()
            ->assertJsonPath('rows.0.status','registered')->assertJsonPath('rows.0.username',null);
    }

    public function test_shared_history_merges_anonymous_visits_after_identification(): void
    {
        [$event,$owner,$service] = $this->fixture();
        $viewer = $this->user();
        $source = $service->createSharedLink($event,$owner,'days',7);
        $entry = route('event-shared-invitations.show',$source->token_ciphertext);
        $continue = route('event-shared-invitations.continue');
        $this->actingAs($viewer)->get($entry)->assertRedirect();
        $this->get($continue)->assertOk();
        $accountVisit = $source->visits()->sole();
        auth()->logout();
        $this->withSession(['event_shared_visitor'=>null,'event_shared_visit_keys'=>[]]);
        $this->get($entry)->assertRedirect();
        $this->get($continue)->assertOk();
        $this->assertSame(2,$source->visits()->count());
        $this->actingAs($viewer)->get($continue)->assertOk();
        $this->get($continue)->assertOk();
        $this->assertSame(2,$source->visits()->count());
        $this->assertSame($accountVisit->id,$source->visits()->whereNull('merged_into_id')->sole()->id);
        $this->assertSame($accountVisit->id,$source->visits()->whereNotNull('merged_into_id')->sole()->merged_into_id);
        $this->assertSame(0,$source->invitations()->count());
        // Logging out in the same browser must not create a new row on every refresh.
        auth()->logout();
        $this->get($continue)->assertOk();
        $this->get($continue)->assertOk();
        $this->assertSame(3,$source->visits()->count());
        $this->assertSame(2,$source->visits()->whereNull('merged_into_id')->count());
    }

    public function test_hourly_and_until_closed_invitation_expiry(): void
    {
        [$event, $owner, $service] = $this->fixture();
        $player = $this->user();
        [$hourly] = $service->issue($event, $owner, null, 2, 'hours');
        [$unlimited, $token] = $service->issue($event, $owner, $player, 0, 'until_closed');
        $this->assertEqualsWithDelta(now()->addHours(2)->timestamp, $hourly->expires_at->timestamp, 2);
        $this->assertNull($unlimited->expires_at);
        $this->assertFalse($unlimited->isExpired());
        $this->travel(3)->hours();
        $this->assertNull($service->externalContext($hourly));
        $this->assertNotNull($service->preview($unlimited, $player));
        $this->assertSame('completed', $service->accept($unlimited, $player)->status);
        $this->travelBack();
        try {
            $service->issue($event, $owner, null, 721, 'hours');
            $this->fail('Invalid hours must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('days', $exception->errors());
        }
    }

    public function test_shared_link_issues_distinct_children_and_revokes_only_pending_children(): void
    {
        [$event, $owner, $service] = $this->fixture();
        $event->update(['starts_at'=>now()->subHours(3),'ends_at'=>now()->subHour()]);
        $player = $this->user();
        $friend = $this->user();
        $source = $service->createSharedLink($event, $owner, 'until_closed', 0);
        $this->assertNull($source->expires_at);
        $this->assertDatabaseCount('account_invitations', 0);
        $this->assertNotNull($service->sharedContext($source));
        $this->assertDatabaseCount('account_invitations', 0);
        $this->assertNotSame($source->token_ciphertext, \Illuminate\Support\Facades\DB::table('event_invitation_links')->where('id',$source->id)->value('token_ciphertext'));
        [$first, $token] = $service->openSharedLink($source, hash('sha256','visitor-a'));
        [$same, $sameToken] = $service->openSharedLink($source, hash('sha256','visitor-a'));
        [$second, $otherToken] = $service->openSharedLink($source, hash('sha256','visitor-b'));
        $this->assertSame($first->id, $same->id);
        $this->assertSame($token, $sameToken);
        $this->assertNotSame($token, $otherToken);
        $this->assertNull($first->recipient_user_id);
        $this->assertNull($first->expires_at);
        $this->assertSame('completed', $service->respondExternal($token, $player, 'accept')->status);
        $this->assertHttp(403, fn () => $service->respondExternal($token, $friend, 'accept'));
        $service->revokeSharedLink($source, $owner);
        $this->assertSame('completed', $first->fresh()->status);
        $this->assertSame('revoked', $second->fresh()->status);
        $this->assertHttp(410, fn () => $service->respondExternal($otherToken, $friend, 'accept'));
        $this->assertHttp(410, fn () => $service->openSharedLink($source->fresh(), hash('sha256','visitor-c')));
        $this->assertDatabaseCount('event_participation_invoices', 0);
    }

    public function test_shared_link_inherits_deadline_and_closure_never_reactivates_it(): void
    {
        [$event, $owner, $service] = $this->fixture();
        $this->assertHttp(403, fn () => $service->createSharedLink($event, $this->user(), 'days', 1));
        $timed = $service->createSharedLink($event, $owner, 'hours', 2);
        $this->travel(1)->hours();
        [$child] = $service->openSharedLink($timed, hash('sha256','visitor-a'));
        $this->assertSame($timed->expires_at->timestamp, $child->expires_at->timestamp);
        $this->travel(2)->hours();
        $this->assertHttp(410, fn () => $service->openSharedLink($timed->fresh(), hash('sha256','visitor-b')));
        $this->assertTrue($child->fresh()->isExpired());
        $this->travelBack();
        $source = $service->createSharedLink($event, $owner, 'until_closed', 0);
        [$pending] = $service->openSharedLink($source, hash('sha256','visitor-c'));
        $event->update(['starts_at'=>now()->subHours(3),'ends_at'=>now()->subHour()]);
        $actor = app(CurrentActorResolver::class)->resolve($owner, null);
        $closure = app(\App\Modules\Event\Application\UseCases\SetEventClosureHandler::class);
        $closure->handle($event->routeIdentifier(), $actor, true);
        $this->assertNotNull($source->fresh()->revoked_at);
        $this->assertSame('revoked', $pending->fresh()->status);
        $closure->handle($event->routeIdentifier(), $actor, false);
        $this->assertHttp(410, fn () => $service->openSharedLink($source->fresh(), hash('sha256','visitor-d')));
    }

    public function test_ordinary_invitation_survives_end_and_records_actual_attendance_without_payment(): void
    {
        [$event, $owner, $service] = $this->fixture();
        $event->update(['is_paid' => true, 'participant_cost_minor' => 130000, 'max_participants' => 1]);
        $player = $this->user();
        $friend = $this->user();
        [$record, $token] = $service->issue($event, $owner, $player, 7);
        $this->assertTrue($record->expires_at->isAfter($event->ends_at));
        $this->travel(2)->days();
        $event->forceFill(['status' => EventStatusEnum::COMPLETED])->save();
        $this->assertNotNull($service->externalContext($record));
        $this->assertNotNull($service->preview($record, $player));
        $this->assertHttp(409, fn () => $service->interested($record, $player));
        $terms = $service->participationTerms($event->fresh());
        $this->assertSame('completed', $service->accept($record, $player, false, $terms['version'])->status);
        $this->assertSame(1, $record->events()->where('event', 'attendance_recorded')->count());
        $this->assertTrue($record->events()->where('event', 'accepted')->sole()->details['actual_attendance']);
        $this->assertTrue($service->canInviteFriend($event->fresh(), $player));
        [$second, $secondToken] = $service->issue($event, $player);
        $this->assertSame('completed', $service->respondExternal($secondToken, $friend, 'accept', false, $terms['version'])->status);
        $this->assertDatabaseHas('event_participants', ['event_id' => $event->id, 'user_id' => $friend->id, 'status' => 'confirmed']);
        $this->assertDatabaseCount('event_participation_invoices', 0);
        $this->assertDatabaseCount('wallet_operations', 0);
        $this->assertDatabaseCount('game_admissions', 0);
        $this->travelBack();
    }

    public function test_ordinary_invitation_during_event_still_respects_capacity_and_expiry(): void
    {
        [$event, $owner, $service] = $this->fixture();
        $event->update(['starts_at' => now()->subHour(), 'ends_at' => now()->addHour()]);
        $player = $this->user();
        [$record] = $service->issue($event, $owner, $player, 1);
        $this->assertSame('completed', $service->accept($record, $player)->status);
        $this->assertSame(0, $record->events()->where('event', 'attendance_recorded')->count());
        $friend = $this->user();
        [$second] = $service->issue($event, $owner, $friend, 1);
        try {
            $service->accept($second, $friend);
            $this->fail('Ordinary acceptance while playing must respect capacity.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('participation', $exception->errors());
        }
        $this->travel(2)->days();
        $this->assertNull($service->externalContext($second->fresh()));
        $this->assertHttp(410, fn () => $service->accept($second, $friend));
        $this->travelBack();
    }

    public function test_after_end_decline_and_closed_boundary_for_ordinary_links(): void
    {
        [$event, $owner, $service] = $this->fixture();
        $recipient = $this->user();
        [$record, $token] = $service->issue($event, $owner);
        $event->update(['starts_at' => now()->subHours(3), 'ends_at' => now()->subHour()]);
        $this->assertHttp(409, fn () => $service->respondExternal($token, $recipient, 'interested'));
        $this->assertNull($record->fresh()->recipient_user_id);
        $this->assertSame('declined', $service->respondExternal($token, $recipient, 'decline')->status);
        [$pending, $pendingToken] = $service->issue($event, $owner);
        $actor = app(CurrentActorResolver::class)->resolve($owner, null);
        app(\App\Modules\Event\Application\UseCases\SetEventClosureHandler::class)->handle($event->routeIdentifier(), $actor, true);
        $this->assertNull($service->externalContext($pending->fresh()));
        $this->assertHttp(410, fn () => $service->respondExternal($pendingToken, $recipient, 'accept'));
        $this->assertHttp(410, fn () => $service->respondExternal($pendingToken, $recipient, 'decline'));
        $this->assertDatabaseMissing('event_participants', ['event_id' => $event->id, 'user_id' => $recipient->id]);
    }

    public function test_interested_is_not_rsvp_and_explicit_acceptance_records_mutual_trust_once(): void
    {
        [$event, $owner, $service] = $this->fixture();
        config()->set('features.invitations.event_trust_recording', true);
        $recipient = $this->user();
        [$record, $token] = $service->issue($event, $owner, $recipient);
        $this->assertSame($record->id, $service->findByToken($token)->id);
        $this->assertHttp(403, fn () => $service->accept($record, $this->user(), true));
        $this->assertNotNull($service->interested($record, $recipient)->interested_at);
        $this->assertDatabaseMissing('event_participants', ['event_id' => $event->id, 'user_id' => $recipient->id]);
        $this->assertDatabaseCount('user_trust_connections', 0);
        $this->assertHttp(422, fn () => $service->accept($record, $recipient));
        $this->assertSame('completed', $service->accept($record, $recipient, true)->status);
        $service->accept($record, $recipient, true);
        $this->assertDatabaseHas('event_participants', ['event_id' => $event->id, 'user_id' => $recipient->id, 'status' => 'confirmed']);
        $this->assertDatabaseCount('user_trust_connections', 2);
        $this->assertSame(1, $record->events()->where('event', 'accepted')->count());
        $this->assertSame(1, $record->events()->where('event', 'completed')->count());
    }

    public function test_full_event_does_not_consume_invitation_or_create_trust(): void
    {
        [$event, $owner, $service] = $this->fixture();
        config()->set('features.invitations.event_trust_recording', true);
        $recipient = $this->user();
        [$record] = $service->issue($event, $owner, $recipient);
        app(JoinEventHandler::class)->handle($event->routeIdentifier(), $this->user());
        try {
            $service->accept($record, $recipient, true);
            $this->fail('A personal invitation cannot bypass capacity.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('participation', $exception->errors());
        }
        $this->assertNull($record->fresh()->accepted_user_id);
        $this->assertDatabaseCount('user_trust_connections', 0);
        $this->assertDatabaseMissing('event_participants', ['event_id' => $event->id, 'user_id' => $recipient->id]);
    }

    public function test_ordinary_self_join_does_not_grant_invitation_trust_and_decline_is_idempotent(): void
    {
        [$event, $owner, $service] = $this->fixture();
        config()->set('features.invitations.event_trust_recording', true);
        $recipient = $this->user();
        [$record] = $service->issue($event, $owner, $recipient);
        app(JoinEventHandler::class)->handle($event->routeIdentifier(), $recipient);
        $this->assertHttp(409, fn () => $service->accept($record, $recipient, true));
        $this->assertDatabaseCount('user_trust_connections', 0);
        $this->assertSame('declined', $service->decline($record, $recipient)->status);
        $service->decline($record->fresh(), $recipient);
        $this->assertSame(1, $record->events()->where('event', 'declined')->count());
        $this->assertDatabaseHas('event_participants', ['event_id' => $event->id, 'user_id' => $recipient->id, 'status' => 'confirmed']);
    }

    public function test_unauthorized_invalid_paid_closed_cancelled_and_revoked_invites_are_denied(): void
    {
        [$event, $owner, $service] = $this->fixture();
        $recipient = $this->user();
        $this->assertHttp(403, fn () => $service->issue($event, $this->user(), $recipient));
        $event->update(['is_paid' => true]);
        $this->assertHttp(409, fn () => $service->issue($event, $owner, $recipient));
        $event->update(['is_paid' => false]);
        [$record] = $service->issue($event, $owner, $recipient);
        $service->revoke($record, $owner);
        $this->assertHttp(410, fn () => $service->accept($record, $recipient));
        $event->update(['status' => EventStatusEnum::COMPLETED, 'starts_at' => now()->subHours(3), 'ends_at' => now()->subHour()]);
        [$historical] = $service->issue($event, $owner, $recipient);
        $this->assertSame('pending', $historical->status);
        $actor = app(CurrentActorResolver::class)->resolve($owner, null);
        app(\App\Modules\Event\Application\UseCases\SetEventClosureHandler::class)->handle($event->routeIdentifier(), $actor, true);
        $this->assertHttp(409, fn () => $service->issue($event, $owner, $recipient));
        $this->assertHttp(410, fn () => $service->accept($historical, $recipient));
        $event->forceFill(['status' => EventStatusEnum::CANCELLED, 'closed_at' => null])->save();
        $this->assertHttp(409, fn () => $service->issue($event, $owner, $recipient));
    }

    public function test_paid_invitation_requires_current_price_acknowledgement_without_payment(): void
    {
        [$event, $owner, $service] = $this->fixture();
        $event->update(['is_paid' => true, 'participant_cost_minor' => 130000]);
        $recipient = $this->user();
        [$record] = $service->issue($event, $owner, $recipient);
        $terms = $service->participationTerms($event);
        $this->assertSame(130000, $terms['amount_minor']);
        $this->assertSame('RUB', $terms['currency']);
        $event->update(['participant_cost_minor' => 150000]);
        foreach ([null, $terms['version']] as $version) {
            try {
                $service->accept($record, $recipient, false, $version);
                $this->fail('Consent to current price is required.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('cost_terms_version', $exception->errors());
            }
        }
        $this->assertDatabaseMissing('event_participants', ['event_id' => $event->id, 'user_id' => $recipient->id]);
        $this->assertNull($record->fresh()->accepted_user_id);
        $newTerms = $service->participationTerms($event->fresh());
        $this->assertSame('completed', $service->accept($record, $recipient, false, $newTerms['version'])->status);
        $this->assertSame(150000, $record->events()->where('event', 'accepted')->sole()->details['participation_terms']['amount_minor']);
        $this->assertDatabaseCount('wallet_operations', 0);
        $this->assertDatabaseCount('venue_booking_payment_attempts', 0);
    }

    public function test_addressed_private_event_does_not_allow_public_rsvp_and_requires_acceptance(): void
    {
        [$event, $owner, $service] = $this->fixture();
        $event->update(['visibility' => EventVisibilityEnum::PRIVATE]);
        $recipient = $this->user();
        $outsider = $this->user();
        [$record] = $service->issue($event, $owner, $recipient);
        $this->assertHttp(403, fn () => $service->accept($record, $outsider));
        $this->assertSame($event->id, $service->preview($record, $recipient)?->id);
        $this->assertNull($service->preview($record, $outsider));
        $this->actingAs($recipient)->get(route('account.invitations.show', $record->public_id))
            ->assertOk()->assertSee($event->title);
        $this->actingAs($outsider)->get(route('account.invitations.show', $record->public_id))->assertNotFound();
        $this->get(route('events.show', $event->routeIdentifier()))->assertNotFound();

        try {
            app(JoinEventHandler::class)->handle($event->routeIdentifier(), $recipient);
            $this->fail('A private event must not allow public RSVP.');
        } catch (\InvalidArgumentException $exception) {
            $this->assertStringContainsString('нельзя присоединиться', $exception->getMessage());
        }
        $this->assertDatabaseMissing('event_participants', ['event_id' => $event->id, 'user_id' => $recipient->id]);
        $this->assertSame('completed', $service->accept($record, $recipient)->status);
        $this->assertDatabaseHas('event_participants', ['event_id' => $event->id, 'user_id' => $recipient->id, 'status' => 'confirmed']);
        $this->assertSame($event->id, app(\App\Modules\Event\Application\UseCases\ShowEventHandler::class)
            ->handle($event->routeIdentifier(), app(CurrentActorResolver::class)->resolve($recipient, null))->id);
        $this->assertDatabaseMissing('event_participants', ['event_id' => $event->id, 'user_id' => $outsider->id]);
    }

    public function test_event_first_game_without_games_accepts_normal_participation(): void
    {
        [$event, $owner, $service] = $this->fixture();
        $event->update(['type' => EventTypeEnum::GAME, 'proposed_time_options' => []]);
        $recipient = $this->user();
        [$record] = $service->issue($event, $owner, $recipient);
        $this->assertSame('completed', $service->accept($record, $recipient)->status);
        $this->assertDatabaseHas('event_participants', ['event_id' => $event->id, 'user_id' => $recipient->id, 'status' => 'confirmed']);
        $this->assertDatabaseCount('games', 0);
    }

    public function test_event_first_games_do_not_assign_sporting_rosters(): void
    {
        [$event, $owner, $service] = $this->fixture();
        $event->update(['type' => EventTypeEnum::GAME, 'proposed_time_options' => []]);
        $actor = app(CurrentActorResolver::class)->resolve($owner, null);
        app(\App\Modules\Event\Application\Services\EventGamePlanningService::class)->initialize($event, $actor, [
            ['title' => 'Первая игра', 'format' => 'streetball_1x1', 'recruitment_mode' => 'individual_draft'],
            ['title' => 'Вторая игра', 'format' => 'streetball_1x1', 'recruitment_mode' => 'individual_draft'],
        ]);
        $recipient = $this->user();
        [$record] = $service->issue($event, $owner, $recipient);
        $this->assertSame('completed', $service->accept($record, $recipient)->status);
        $this->assertDatabaseHas('event_participants', ['event_id' => $event->id, 'user_id' => $recipient->id, 'status' => 'confirmed']);
        $this->assertSame(2, $event->games()->count());
        $this->assertDatabaseCount('game_admissions', 0);
        $this->assertDatabaseCount('game_roster_entries', 0);
    }

    public function test_standalone_game_uses_native_admission_not_confirmed_participation(): void
    {
        [$event, $owner, $service] = $this->fixture();
        $event->update(['type' => EventTypeEnum::GAME, 'max_participants' => 10]);
        $actor = app(CurrentActorResolver::class)->resolve($owner, null);
        $game = app(\App\Modules\Event\Application\Services\StandaloneGameFormationService::class)->initialize(
            $event, $actor, null, null, 1, 1, recruitmentMode: \App\Modules\Event\Domain\Enums\GameRecruitmentModeEnum::INDIVIDUAL_DRAFT);
        $recipient = $this->user();
        config()->set('features.invitations.event_trust_recording', true);
        [$record] = $service->issue($event, $owner, $recipient);
        $this->assertSame('completed', $service->accept($record, $recipient, true)->status);
        $this->assertSame('completed', $service->accept($record, $recipient, true)->status);
        $this->assertDatabaseHas('game_admissions', ['game_id' => $game->id, 'user_id' => $recipient->id, 'status' => 'accepted']);
        $this->assertDatabaseCount('game_admissions', 1);
        $this->assertDatabaseMissing('event_participants', ['event_id' => $event->id, 'user_id' => $recipient->id]);
        $this->assertDatabaseCount('game_roster_entries', 0);
        $this->assertDatabaseCount('user_trust_connections', 0);
        $this->assertSame(['admission_active' => true, 'participation_confirmed' => false], $service->gameResult($record->fresh(), $recipient));
        $this->actingAs($recipient)->get(route('account.invitations.show', $record->public_id))
            ->assertOk()->assertSee('Вы включены в пул игроков');
        $this->assertHttp(409, fn () => $service->issue($event, $owner, $recipient));
        $other = $this->user();
        [$second] = $service->issue($event, $owner, $other);
        $service->accept($second, $other, true);
        app(\App\Modules\Event\Application\Services\StandaloneGameFormationService::class)->confirmIndividuals(
            $game, $actor, [$recipient->id], [$other->id]);
        $this->assertDatabaseCount('user_trust_connections', 4);
        $service->finalizeGameTrust($event->id);
        $service->finalizeGameTrust($event->id);
        $this->assertSame(['admission_active' => true, 'participation_confirmed' => true], $service->gameResult($record->fresh(), $recipient));
        $this->assertDatabaseCount('user_trust_connections', 4);
        $this->assertSame(1, $record->events()->where('event', 'trust_recording_result')->count());
    }

    public function test_standalone_team_recruitment_cannot_be_bypassed_by_personal_player_invite(): void
    {
        [$event, $owner, $service] = $this->fixture();
        $event->update(['type' => EventTypeEnum::GAME]);
        $actor = app(CurrentActorResolver::class)->resolve($owner, null);
        app(\App\Modules\Event\Application\Services\StandaloneGameFormationService::class)->initialize(
            $event, $actor, null, null, 1, 1, recruitmentMode: \App\Modules\Event\Domain\Enums\GameRecruitmentModeEnum::PREFORMED_TEAMS);
        $this->assertFalse($service->canIssue($event, $owner));
        $this->assertHttp(409, fn () => $service->issue($event, $owner, $this->user()));
        $this->assertDatabaseCount('game_admissions', 0);
    }

    public function test_organizer_send_creates_one_internal_notification_without_reserving_seat(): void
    {
        [$event, $owner] = $this->fixture();
        $recipient = $this->user();
        $recipient->update(['username' => 'invite_search_player']);
        $params = [$event->routeIdentifier()];
        $index = route('events.participation-invitations.index', $params);
        $store = route('events.participation-invitations.store', $params);
        $this->actingAs($recipient)->get($index)->assertForbidden();
        $this->post($store, ['user_id' => $owner->id, 'days' => 7])->assertForbidden();

        $this->actingAs($owner)->get($index)
            ->assertOk()
            ->assertSee('Имя, никнейм или логин')
            ->assertSee('data-entity-predictive-search', false)
            ->assertSee('data-entity-predictive-value', false)
            ->assertSee('data-entity-predictive-submit disabled', false)
            ->assertSee('class="select-control"', false)
            ->assertDontSee('Найдите участника MSKBA по имени или логину.')
            ->assertDontSee('Подходящие пользователи не найдены.');
        $this->getJson($index.'?query=i')->assertOk()->assertJsonCount(0, 'candidates');
        $this->getJson($index.'?query=invite_search_player')
            ->assertOk()->assertJsonPath('candidates.0.id', $recipient->id)
            ->assertJsonPath('candidates.0.name', $recipient->nickname ?: $recipient->username);
        $this->actingAs($recipient)->getJson($index.'?query=invite_search_player')->assertForbidden();
        $this->actingAs($owner);
        $this->post($store, ['user_id' => $recipient->id, 'days' => 7])->assertRedirect();
        $record = \App\Modules\Invitation\Domain\Models\AccountInvitation::query()->eventParticipation()->sole();
        $notification = \App\Modules\Notification\Domain\Models\UserNotification::query()
            ->where('user_id', $recipient->id)->where('title', 'Приглашение на мероприятие')->sole();
        $this->assertSame(route('account.invitations.show', $record->public_id, absolute: false), $notification->action_url);
        $this->assertSame(['in_app'], $notification->payload['delivery_channels']);
        $this->assertNotNull($record->sent_at);
        $this->assertSame('sent', $record->progress);
        $this->getJson($index.'?query=invite_search_player')->assertOk()
            ->assertJsonPath('candidates.0.id', $recipient->id)
            ->assertJsonPath('candidates.0.disabled', true)
            ->assertJsonPath('candidates.0.meta', 'Приглашение уже отправлено')
            ->assertJsonPath('candidates.0.href', route('events.participation-invitations.index', [$event->routeIdentifier(), 'page' => 1], absolute: false).'#sent-invitation-'.$record->id);
        $this->get($index)->assertOk()->assertSee('id="sent-invitation-'.$record->id.'"', false)->assertSee('Получатель')->assertSee($recipient->username);
        $this->get(route('account.invitations.show', $record->public_id))->assertOk()->assertSee('Получатель')->assertSee($recipient->username);

        $this->assertNull($record->accepted_user_id);
        $this->assertDatabaseMissing('event_participants', ['event_id' => $event->id, 'user_id' => $recipient->id]);
        $this->post($store, ['user_id' => $recipient->id, 'days' => 7])->assertStatus(409);
        $this->assertSame(1, \App\Modules\Notification\Domain\Models\UserNotification::query()
            ->where('user_id', $recipient->id)->where('title', 'Приглашение на мероприятие')->count());
        $this->assertSame(1, $record->events()->where('event', 'sent')->count());
        $this->actingAs($recipient)->get($notification->action_url)->assertOk();
        $this->assertNull($record->fresh()->accepted_user_id);
    }

    public function test_discoverable_closed_profile_can_receive_personal_invitation_without_public_consent(): void
    {
        [$event, $owner] = $this->fixture();
        $recipient = $this->user();
        $recipient->forceFill(['username' => 'apelsin_picker_test', 'personal_data_distribution_required_at' => now(), 'personal_data_distribution_setup_completed_at' => now()])->save();
        $recipient->profile()->update(['first_name' => 'SecretGiven', 'last_name' => 'SecretFamily']);
        foreach (['discoverability' => 'everyone', 'group_invitations' => 'everyone', 'profile' => 'nobody', 'avatar' => 'nobody'] as $type => $visibility) {
            $recipient->privacySettings()->updateOrCreate(['type' => $type], ['visibility' => $visibility]);
        }
        $index = route('events.participation-invitations.index', $event->routeIdentifier());
        $this->actingAs($owner)->getJson($index.'?query=apelsin_picker')->assertOk()
            ->assertJsonFragment(['id' => $recipient->id])->assertJsonMissing(['name' => 'SecretGiven SecretFamily']);
        $this->getJson($index.'?query=SecretFamily')->assertOk()->assertJsonCount(0, 'candidates');
        $this->assertNull(app(\App\Modules\Identity\Application\Services\PublicUserProfileService::class)->catalogEntry($recipient, $owner));
        $this->post(route('events.participation-invitations.store', $event->routeIdentifier()), ['user_id' => $recipient->id, 'expiry_unit' => 'days', 'days' => 3])->assertRedirect();
        $this->assertDatabaseHas('account_invitations', ['recipient_user_id' => $recipient->id, 'scope_id' => $event->id]);
    }

    public function test_workspace_composer_uses_shared_expiry_and_sender_can_revoke_from_detail_fragment(): void
    {
        [$event, $owner] = $this->fixture();
        $recipient = $this->user();
        $other = $this->user();
        $index = route('events.participation-invitations.index', $event->routeIdentifier());
        $store = route('events.participation-invitations.store', $event->routeIdentifier());
        $html = $this->actingAs($owner)->get($index)->assertOk()
            ->assertSee('data-invitation-composer-tabs', false)->assertSee('data-invite-panel="user"', false)
            ->assertSee('data-invite-panel="link"', false)->getContent();
        $this->assertSame(2, substr_count($html, 'name="expiry_unit"'));
        $this->post($store, ['user_id' => $recipient->id, 'expiry_unit' => 'hours', 'days' => 3])->assertRedirect();
        $this->postJson($store, ['external' => true, 'link_type' => 'individual', 'expiry_unit' => 'hours', 'days' => 3])->assertCreated();
        $records = \App\Modules\Invitation\Domain\Models\AccountInvitation::query()->eventParticipation()->get();
        $this->assertCount(2, $records);
        foreach ($records as $record) {
            $this->assertEqualsWithDelta(now()->addHours(3)->timestamp, $record->expires_at->timestamp, 5);
        }
        $record = $records->firstWhere('recipient_user_id', $recipient->id);
        $url = route('account.invitations.show', $record->public_id);
        $action = route('account.invitations.respond', $record->public_id);
        $this->get($index)->assertOk()->assertSee('data-invitation-details-open', false);
        $this->get($url.'?detail_fragment=1')->assertOk()->assertSee('data-invitation-detail-content', false)
            ->assertSee('Отозвать')->assertSee('data-invitation-revoke', false)->assertDontSee('<html', false);
        $this->get($url)->assertOk()->assertSee('data-invitation-revoke', false);
        $this->actingAs($other)->get($url.'?detail_fragment=1')->assertNotFound();
        $this->actingAs($recipient)->get($url.'?detail_fragment=1')->assertNotFound();
        $this->postJson($action, ['decision' => 'revoke'])->assertForbidden();
        $this->actingAs($owner)->postJson($action, ['decision' => 'revoke'])->assertOk()->assertJsonPath('status', 'revoked');
        $this->assertSame('revoked', $record->fresh()->status);
        $this->get($url.'?detail_fragment=1')->assertOk()->assertSee('Отозвано')->assertDontSee('data-invitation-revoke', false);
        $this->get($url)->assertOk()->assertDontSee('data-invitation-revoke', false);
        $this->post($store, ['user_id' => $recipient->id, 'expiry_unit' => 'until_closed'])->assertRedirect();
        $this->assertNull(\App\Modules\Invitation\Domain\Models\AccountInvitation::query()->latest('id')->first()->expires_at);
    }

    public function test_recipient_can_decline_when_original_organizer_is_blocked(): void
    {
        [$event, $owner, $service] = $this->fixture();
        $recipient = $this->user();
        [$record] = $service->issue($event, $owner, $recipient);
        $owner->forceFill(['status' => UserStatusEnum::BLOCKED])->save();

        $this->assertHttp(403, fn () => $service->accept($record, $recipient));
        $this->assertSame('declined', $service->decline($record, $recipient)->status);
        $this->assertSame('declined', $service->decline($record, $recipient)->status);
        $this->assertSame(1, $record->events()->where('event', 'declined')->count());
        $this->assertNull($record->fresh()->accepted_user_id);
        $this->assertDatabaseMissing('event_participants', ['event_id' => $event->id, 'user_id' => $recipient->id]);
    }

    private function assertHttp(int $status, callable $operation): void
    {
        try {
            $operation();
            $this->fail('Expected operation to be denied.');
        } catch (HttpException $exception) {
            $this->assertSame($status, $exception->getStatusCode());
        }
    }

    public function test_app_management_breadcrumb_uses_event_and_current_page_title(): void
    {
        [$event, $owner] = $this->fixture();
        config()->set('themes.active', 'mskba_app');
        app()->forgetInstance(\App\Presentation\Theming\ThemeResolver::class);
        \Illuminate\Support\Facades\View::replaceNamespace('theme', resource_path('themes/mskba_app/views'));

        $html = $this->actingAs($owner)->get(route('events.participation-invitations.index', $event->routeIdentifier()))
            ->assertOk()
            ->assertSee('href="'.route('events.show', $event->routeIdentifier()).'"', false)
            ->getContent();
        $this->assertMatchesRegularExpression('~<span\s+aria-current="page"\s*>Персональные приглашения</span>~u', $html);
        $this->assertDoesNotMatchRegularExpression('~<span\s+aria-current="page"\s*>Страница</span>~u', $html);
    }

    public function test_app_recipient_landing_uses_real_event_and_server_confirmed_receipt(): void
    {
        [$event, $owner, $service] = $this->fixture();
        $event->update(['max_participants' => 4]);
        $event->venue->location->address->update([
            'city' => 'Москва',
            'street' => 'Лобненская улица',
            'building' => '13к2',
            'full_address' => '127644, Россия, Москва, Лобненская улица, 13к2',
        ]);
        $recipient = $this->user();
        [$record] = $service->issue($event, $owner, $recipient);
        config()->set('themes.active', 'mskba_app');
        app()->forgetInstance(\App\Presentation\Theming\ThemeResolver::class);
        \Illuminate\Support\Facades\View::replaceNamespace('theme', resource_path('themes/mskba_app/views'));
        $url = route('account.invitations.show', $record->public_id);
        $this->actingAs($recipient)->get($url)->assertOk()
            ->assertSee('data-event-invitation-landing', false)
            ->assertSee($event->title)
            ->assertSee('Москва, Лобненская улица, 13к2')
            ->assertDontSee('127644, Россия, Москва, Лобненская улица, 13к2')
            ->assertSee('data-venue-id="'.$event->venue_id.'"', false)
            ->assertSee('data-venue-map-open', false)
            ->assertSee('data-venue-map-dialog', false)
            ->assertSee('id="invitation-decline"', false)
            ->assertDontSee('data-invitation-auto-open', false);
        $this->post(route('account.invitations.respond', $record->public_id), ['decision' => 'accept'])->assertRedirect($url);
        $this->assertSame('completed', $record->fresh()->status);
        $this->get($url)->assertOk()->assertSee('Пригласить друга');
        $this->actingAs($this->user())->get($url)->assertNotFound();
    }

    public function test_valid_external_link_grants_only_its_private_event_prologue(): void
    {
        [$event, $owner, $service] = $this->fixture();
        $event->update(['visibility' => EventVisibilityEnum::PRIVATE]);
        [$record, $token] = $service->issue($event, $owner);
        $wall = route('events.wall.index', ['event' => $event->routeIdentifier(), 'invitation_context' => 'external']);
        $this->getJson($wall)->assertNotFound();
        $this->get(route('event-invitations.show', $token))->assertRedirect(route('event-invitations.continue'));
        $this->getJson($wall)->assertOk()->assertJsonPath('can_post', false);
        $this->getJson(route('events.wall.index', $event->routeIdentifier()))->assertNotFound();
        $this->getJson($wall.'&report=1')->assertNotFound();
        $this->assertNull($record->fresh()->recipient_user_id);
        $service->revoke($record, $owner);
        $this->getJson($wall)->assertNotFound();
    }

    public function test_addressed_private_prologue_and_decline_reason_are_recipient_scoped(): void
    {
        [$event, $owner, $service] = $this->fixture();
        $event->update(['visibility' => EventVisibilityEnum::PRIVATE]);
        $recipient = $this->user();
        [$record] = $service->issue($event, $owner, $recipient);
        $wall = route('events.wall.index', ['event' => $event->routeIdentifier(), 'invitation_context' => $record->public_id]);
        $this->actingAs($this->user())->getJson($wall)->assertNotFound();
        $this->actingAs($recipient)->getJson($wall)->assertOk();
        $this->post(route('account.invitations.respond', $record->public_id), ['decision' => 'decline', 'decline_reason' => 'Не подходит время'])->assertRedirect();
        $this->assertSame('declined', $record->fresh()->status);
        $this->assertSame('Не подходит время', $record->events()->where('event', 'declined')->sole()->details['reason']);
        $this->getJson($wall)->assertNotFound();
        $service->decline($record->fresh(), $recipient, 'Другая причина');
        $this->assertSame('Не подходит время', $record->events()->where('event', 'declined')->sole()->details['reason']);
    }

    public function test_app_ended_invitation_uses_read_only_report_and_two_decisions(): void
    {
        [$event, $owner, $service] = $this->fixture();
        $event->update(['is_paid' => true, 'participant_cost_minor' => 130000, 'participant_cost_auto' => true]);
        $recipient = $this->user();
        [$record, $token] = $service->issue($event, $owner, $recipient);
        config()->set('themes.active', 'mskba_app');
        app()->forgetInstance(\App\Presentation\Theming\ThemeResolver::class);
        \Illuminate\Support\Facades\View::replaceNamespace('theme', resource_path('themes/mskba_app/views'));
        $url = route('account.invitations.show', $record->public_id);
        $this->actingAs($recipient)->get($url)->assertOk()->assertSee('value="interested"', false);
        $event->forceFill(['starts_at'=>now()->subHours(3), 'ends_at'=>now()->subHour(), 'result_description'=>'Итоги баскетбольной игры'])->save();
        $this->get($url)->assertOk()
            ->assertSee('Мероприятие уже состоялось')->assertSee('Подробнее')
            ->assertSee('href="'.route('events.show', $event->routeIdentifier()).'"', false)
            ->assertSee('Подтвердить участие')->assertSee('Как это было')->assertSee('Итоги баскетбольной игры')
            ->assertSee('data-event-report-readonly', false)->assertSee('data-invitation-sticky', false)
            ->assertDontSee('value="interested"', false)->assertDontSee('data-invitation-question', false)
            ->assertDontSee('data-report-reaction=', false)->assertDontSee('data-venue-play-message-form', false)
            ->assertDontSee('Предварительная стоимость: общая сумма мероприятия делится на планируемое число участников.')
            ->assertDontSee('Свободных мест');
        $service->accept($record, $recipient, false, $service->participationTerms($event->fresh())['version']);
        $this->get($url)->assertOk()->assertSee('data-event-report-readonly', false)->assertDontSee('data-venue-play-message-form', false);
        $report = route('events.wall.index', ['event'=>$event->routeIdentifier(),'report'=>1,'invitation_readonly'=>1]);
        $this->getJson($report)->assertOk()->assertJsonPath('can_post', false)->assertJsonPath('can_react', false);
        $this->getJson(route('events.wall.index', ['event'=>$event->routeIdentifier(),'report'=>1]))->assertOk()->assertJsonPath('can_post', true);
    }

    public function test_guest_external_landing_replaces_stale_interested_intent_after_end(): void
    {
        [$event, $owner, $service] = $this->fixture();
        [$record, $token] = $service->issue($event, $owner);
        config()->set('themes.active', 'mskba_app');
        app()->forgetInstance(\App\Presentation\Theming\ThemeResolver::class);
        \Illuminate\Support\Facades\View::replaceNamespace('theme', resource_path('themes/mskba_app/views'));
        $url = route('event-invitations.continue');
        $this->get(route('event-invitations.show', $token))->assertRedirect($url);
        $formKey = app(\App\Modules\Invitation\Presentation\Http\Support\InvitationIntentSession::class)->formKey($record);
        $this->post(route('event-invitations.begin'), ['invitation_form_key'=>$formKey,'decision'=>'interested'])->assertRedirect($url);
        $event->update(['starts_at'=>now()->subHours(3),'ends_at'=>now()->subHour()]);
        $this->get($url)->assertOk()->assertSee('Мероприятие уже состоялось')->assertSee('Как это было')
            ->assertSee('data-event-report-readonly', false)->assertSee('Подтвердить участие')
            ->assertDontSee('value="interested"', false)->assertDontSee('Ваш выбор:')
            ->assertDontSee('data-venue-play-message-form', false);
        $this->assertNull($record->fresh()->recipient_user_id);
        $this->postJson(route('event-invitations.begin'), ['invitation_form_key'=>$formKey,'decision'=>'interested'])->assertConflict();
        $actor = app(CurrentActorResolver::class)->resolve($owner, null);
        app(\App\Modules\Event\Application\UseCases\SetEventClosureHandler::class)->handle($event->routeIdentifier(), $actor, true);
        $this->get($url)->assertOk()->assertSee('Приглашение больше не действует')->assertDontSee('name="decision" value="accept"', false);
    }

    public function test_ended_private_report_is_readable_only_through_current_invitation_scope(): void
    {
        [$event, $owner, $service] = $this->fixture();
        $event->update(['visibility'=>EventVisibilityEnum::PRIVATE, 'starts_at'=>now()->subHours(3), 'ends_at'=>now()->subHour()]);
        $recipient = $this->user();
        [$record, $token] = $service->issue($event, $owner);
        $this->actingAs($owner)->postJson(route('events.wall.store', ['event'=>$event->routeIdentifier(),'report'=>1]), [
            'body'=>'Спасибо за игру','client_request_id'=>(string)\Illuminate\Support\Str::uuid(),
        ])->assertCreated();
        auth()->logout();
        \Illuminate\Support\Facades\Storage::fake('local');
        \Illuminate\Support\Facades\Storage::disk('local')->put('event-reports/test.webp', 'report-photo-fixture');
        $photo = $event->media()->create(['collection'=>'event_report_media','source'=>'upload','disk'=>'local','path'=>'event-reports/test.webp','mime'=>'image/webp','size'=>20,'sort_order'=>1]);
        $wall = route('events.wall.index', ['event'=>$event->routeIdentifier(),'report'=>1,'invitation_readonly'=>1,'invitation_context'=>'external']);
        $media = route('events.report.media', [$event->routeIdentifier(),$photo->id,'invitation_context'=>'external']);
        $this->getJson($wall)->assertNotFound();
        $this->get($media)->assertNotFound();
        $this->get(route('event-invitations.show', $token))->assertRedirect(route('event-invitations.continue'));
        $this->getJson($wall)->assertOk()->assertJsonPath('can_post', false)->assertJsonPath('can_react', false)
            ->assertJsonPath('entries.0.text', 'Спасибо за игру')->assertJsonPath('entries.0.can_edit', false)->assertJsonPath('entries.0.can_delete', false);
        $this->get($media)->assertOk();
        $this->getJson(route('events.wall.index', ['event'=>$event->routeIdentifier(),'report'=>1]))->assertNotFound();
        $this->actingAs($recipient)->postJson(route('events.wall.store', ['event'=>$event->routeIdentifier(),'report'=>1,'invitation_context'=>'external']), ['body'=>'Недопустимый комментарий','client_request_id'=>(string)\Illuminate\Support\Str::uuid()])->assertForbidden();
        $service->revoke($record, $owner);
        $this->getJson($wall)->assertNotFound();
        $this->get($media)->assertNotFound();
    }

    public function test_app_recipient_price_hint_distinguishes_calculated_fixed_and_free_cost(): void
    {
        [$event, $owner, $service] = $this->fixture();
        $event->update([
            'is_paid' => true, 'max_participants' => 10,
            'total_cost_minor' => 1540000, 'participant_cost_minor' => 154000,
            'participant_cost_auto' => true,
        ]);
        $recipient = $this->user();
        [$record] = $service->issue($event, $owner, $recipient);
        config()->set('themes.active', 'mskba_app');
        app()->forgetInstance(\App\Presentation\Theming\ThemeResolver::class);
        \Illuminate\Support\Facades\View::replaceNamespace('theme', resource_path('themes/mskba_app/views'));
        $url = route('account.invitations.show', $record->public_id);
        $this->actingAs($recipient)->get($url)->assertOk()
            ->assertSee('Как рассчитана стоимость участия')
            ->assertSee('Предварительная стоимость: общая сумма мероприятия делится на планируемое число участников.');
        $event->update(['participant_cost_auto' => false]);
        $this->get($url)->assertOk()
            ->assertSee('Стоимость указана за одного участника. Принятие приглашения не является оплатой.')
            ->assertDontSee('Предварительная стоимость: общая сумма мероприятия делится на планируемое число участников.');
        $event->update(['is_paid' => false, 'participant_cost_minor' => null, 'total_cost_minor' => null]);
        $this->get($url)->assertOk()->assertDontSee('Как рассчитана стоимость участия');
    }
}
