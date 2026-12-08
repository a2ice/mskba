<?php

namespace Tests\Feature\Invitation;

use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Invitation\Application\Services\PersonalFriendInvitationService;
use App\Modules\Telegram\Application\Services\TelegramMiniAppStartDestinationResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

final class MobileInvitationApiTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        config()->set('features.invitations.personal_friends', true);
        config()->set('features.invitations.mobile_api', true);
        config()->set('features.invitations.mini_app', true);
        $issuer = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
        $recipient = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
        $outsider = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
        $record = app(PersonalFriendInvitationService::class)->issue($issuer, $recipient);

        return [$issuer, $recipient, $outsider, $record];
    }

    private function bearer(User $user, array $abilities): static
    {
        Auth::forgetGuards();

        return $this->withToken($user->createToken('invitation-test', $abilities, now()->addHour())->plainTextToken);
    }

    public function test_bearer_abilities_scope_and_explicit_response(): void
    {
        [$issuer, $recipient, $outsider, $record] = $this->fixture();
        $index = route('api.v1.me.invitations.index');
        $detail = route('api.v1.me.invitations.show', $record->public_id);
        $respond = route('api.v1.me.invitations.respond', $record->public_id);
        $this->getJson($detail)->assertUnauthorized();
        $this->bearer($recipient, ['profile:read'])->getJson($detail)->assertForbidden();
        $this->bearer($outsider, ['invitations:read', 'invitations:write'])->getJson($detail)->assertNotFound();
        $this->postJson($respond, ['decision' => 'accept', 'friend_acknowledged' => true])->assertNotFound();
        $this->getJson($index)->assertOk()->assertJsonCount(0, 'data');
        $this->bearer($recipient, ['invitations:read'])->getJson($index)
            ->assertOk()->assertJsonPath('data.0.id', $record->public_id)
            ->assertJsonPath('data.0.direction', 'incoming')
            ->assertJsonPath('meta.has_more', false);
        $this->getJson($detail)->assertOk()->assertJsonPath('data.decision_status', 'pending')
            ->assertJsonMissingPath('data.token_hash')->assertJsonMissingPath('data.contact_value');
        $this->postJson($respond, ['decision' => 'accept', 'friend_acknowledged' => true])->assertForbidden();
        $this->assertNull($record->fresh()->accepted_user_id);
        $this->bearer($issuer, ['invitations:write'])->postJson($respond, ['decision' => 'accept', 'friend_acknowledged' => true])->assertForbidden();
        $this->bearer($recipient, ['invitations:write'])->postJson($respond, ['decision' => 'accept'])->assertUnprocessable();
        $this->postJson($respond, ['decision' => 'accept', 'friend_acknowledged' => true])
            ->assertOk()->assertJsonPath('data.decision_status', 'accepted');
        $this->assertSame('completed', $record->fresh()->status);
        $this->assertDatabaseCount('user_trust_connections', 2);
        config()->set('features.invitations.mobile_api', false);
        $this->postJson($respond, ['decision' => 'accept', 'friend_acknowledged' => true])->assertNotFound();
    }

    public function test_mini_app_destination_is_scoped_and_does_not_accept(): void
    {
        [$issuer, $recipient, $outsider, $record] = $this->fixture();
        $resolver = app(TelegramMiniAppStartDestinationResolver::class);
        $start = 'invitation_'.$record->public_id;
        $expected = route('account.invitations.show', $record->public_id, false);
        $this->assertNull($resolver->resolve($start));
        $this->assertNull($resolver->resolve($start, $outsider->id));
        $this->assertSame($expected, $resolver->resolve($start, $recipient->id));
        $this->assertSame($expected, $resolver->resolve($start, $issuer->id));
        $this->assertNull($record->fresh()->accepted_user_id);
        $this->assertDatabaseCount('user_trust_connections', 0);
        config()->set('features.invitations.mini_app', false);
        $this->assertNull($resolver->resolve($start, $recipient->id));
    }
}
