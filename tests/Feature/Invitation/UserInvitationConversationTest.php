<?php

namespace Tests\Feature\Invitation;

use App\Modules\Identity\Domain\Enums\UserPrivacySettingTypeEnum;
use App\Modules\Identity\Domain\Enums\UserPrivacyVisibilityEnum;
use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Invitation\Application\Services\PersonalFriendInvitationService;
use App\Modules\Invitation\Application\Services\UserInvitationConversation;
use App\Modules\Notification\Application\Services\DirectMessageBlockService;
use App\Modules\Notification\Domain\Models\RequestThread;
use App\Modules\Notification\Domain\Models\UserNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class UserInvitationConversationTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        config()->set('features.invitations.personal_friends', true);
        config()->set('features.invitations.context_dialogs', true);
        $issuer = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
        $recipient = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
        $outsider = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
        foreach ([$issuer, $recipient] as $user) {
            $user->privacySettings()->updateOrCreate(['type' => UserPrivacySettingTypeEnum::MESSAGES->value],
                ['visibility' => UserPrivacyVisibilityEnum::NOBODY->value]);
        }
        $service = app(PersonalFriendInvitationService::class);
        $record = $service->issue($issuer, $recipient);

        return [$issuer, $recipient, $outsider, $service, $record];
    }

    public function test_private_discussion_never_creates_thread_on_get_and_checks_both_identity_and_privacy(): void
    {
        [$issuer, $recipient, $outsider, $service, $record] = $this->fixture();
        $detail = route('account.invitations.show', $record->public_id);
        $send = route('account.invitations.messages.store', $record->public_id);
        $this->actingAs($issuer)->get($detail)->assertOk()->assertSee('Обсуждение приглашения');
        $this->assertSame(0, RequestThread::query()->where('type', 'user_invitation')->count());
        $this->post($send, ['body' => 'Запрещённое сообщение'])->assertForbidden();
        $this->actingAs($outsider)->get($detail)->assertNotFound();
        $this->post($send, ['body' => 'Чужое сообщение'])->assertNotFound();

        $recipient->privacySettings()->where('type', UserPrivacySettingTypeEnum::MESSAGES->value)
            ->update(['visibility' => UserPrivacyVisibilityEnum::EVERYONE->value]);
        $this->actingAs($issuer)->post($send, ['body' => '<script>private-message</script>'])->assertRedirect($detail);
        $thread = RequestThread::query()->where('type', 'user_invitation')->sole();
        $this->assertSame($record->id, $thread->subject_id);
        $this->assertSame(1, $thread->messages()->count());
        $this->assertNull($record->fresh()->accepted_user_id);
        $notice = UserNotification::query()->where('user_id', $recipient->id)
            ->where('payload->source', 'user.invitation.message')->sole();
        $this->assertStringNotContainsString('private-message', $notice->body);
        $this->assertSame(route('account.invitations.show', $record->public_id, absolute: false), $notice->action_url);
        $this->assertDatabaseCount('user_trust_connections', 0);
        $cards = app(UserInvitationConversation::class);
        $this->assertSame(1, $cards->cards($recipient)->first()['unread_count']);
        $otherUnread = UserNotification::query()->where('user_id', $recipient->id)
            ->where('id', '!=', $notice->id)->where('status', 'new')->count();
        $counts = app(\App\Modules\Notification\Application\Services\UserNotificationCounterStore::class);
        $this->assertSame($otherUnread + 1, $counts->get($recipient->id));
        $this->actingAs($outsider)->get($detail)->assertNotFound();
        $this->assertSame(1, $cards->cards($recipient)->first()['unread_count']);
        $this->actingAs($recipient)->get($detail)->assertOk()->assertSee('&lt;script&gt;private-message&lt;/script&gt;', false)
            ->assertDontSee('<script>private-message</script>', false);
        $this->assertSame('read', $notice->fresh()->status->value);
        $this->assertSame(0, $cards->cards($recipient)->first()['unread_count']);
        $this->assertSame($otherUnread, $counts->get($recipient->id));
        $this->post($send, ['body' => 'Ответ по приглашению'])->assertRedirect($detail);
        $this->assertSame(2, $thread->messages()->count());
        $cards = app(UserInvitationConversation::class);
        $this->assertSame(1, $cards->cards($recipient)->count());
        $this->assertSame(0, $cards->cards($outsider)->count());

        $service->respond($record, $recipient, 'decline');
        $this->post($send, ['body' => 'После отказа'])->assertForbidden();
        $this->get($detail)->assertOk()->assertSee('Ответ по приглашению');

        // A new invitation for the same pair does not inherit reply consent.
        $next = $service->issue($issuer, $recipient);
        $this->post(route('account.invitations.messages.store', $next->public_id),
            ['body' => 'Ответ в другом контексте'])->assertForbidden();
        $this->assertSame(1, RequestThread::query()->where('type', 'user_invitation')->count());
        $this->assertSame(2, $thread->messages()->count());

        app(DirectMessageBlockService::class)->update($recipient, $issuer, true);
        $this->get($detail)->assertOk()->assertDontSee('private-message')->assertDontSee('Ответ по приглашению');
        $this->assertSame(0, $cards->cards($recipient)->count());
        $this->assertSame(2, $thread->messages()->count());
    }

    public function test_disabled_dialog_flag_and_revoked_invitation_do_not_allow_writes(): void
    {
        [$issuer, $recipient, $outsider, $service, $record] = $this->fixture();
        $recipient->privacySettings()->where('type', UserPrivacySettingTypeEnum::MESSAGES->value)
            ->update(['visibility' => UserPrivacyVisibilityEnum::EVERYONE->value]);
        $send = route('account.invitations.messages.store', $record->public_id);
        $this->actingAs($issuer);
        config()->set('features.invitations.context_dialogs', false);
        $this->post($send, ['body' => 'Отключено'])->assertNotFound();
        config()->set('features.invitations.context_dialogs', true);
        $service->revoke($record, $issuer);
        $this->post($send, ['body' => 'Аннулировано'])->assertForbidden();
        $this->assertSame(0, RequestThread::query()->where('type', 'user_invitation')->count());
    }
}
