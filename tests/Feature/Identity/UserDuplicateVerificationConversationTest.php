<?php

namespace Tests\Feature\Identity;

use App\Filament\Backoffice\Resources\UserDuplicates\UserDuplicateResource;
use App\Modules\Identity\Application\Services\UserDuplicateDetector;
use App\Modules\Identity\Application\Services\UserDuplicateVerificationConversation as Conversation;
use App\Modules\Identity\Application\UseCases\ResolveUserDuplicateHandler;
use App\Modules\Identity\Domain\Enums\UserDuplicateEvidenceTypeEnum;
use App\Modules\Identity\Domain\Enums\UserDuplicateStatusEnum;
use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Enums\UserSystemRoleEnum as Role;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Notification\Domain\Models\RequestThread;
use App\Modules\Notification\Infrastructure\Broadcasting\ConversationChangedBroadcast;
use App\Presentation\Theming\ThemeResolver;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

final class UserDuplicateVerificationConversationTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        $staff = User::factory()->create(['system_role' => Role::SUPERADMIN, 'status' => UserStatusEnum::CONFIRMED]);
        $primary = User::factory()->create(['username' => 'primary_fixture']);
        $source = User::factory()->create(['username' => 'source_fixture']);
        $candidate = app(UserDuplicateDetector::class)->observeEvidence($primary, $source, UserDuplicateEvidenceTypeEnum::MANUAL, 'fixture');
        $service = app(Conversation::class);
        $check = $service->start($staff, $candidate, $primary->id);
        $first = RequestThread::query()->where('subject_id', $candidate->id)->where('type', Conversation::PRIMARY)->firstOrFail();
        $second = RequestThread::query()->where('subject_id', $candidate->id)->where('type', Conversation::SOURCE)->firstOrFail();

        return [$staff, $primary, $source, $candidate, $service, $check, $first, $second];
    }

    private function forbidden(callable $action, int $status = 403): void
    {
        try {
            $action();
            $this->fail('Forbidden action succeeded.');
        } catch (HttpExceptionInterface $exception) {
            $this->assertSame($status, $exception->getStatusCode());
        }
    }

    public function test_two_dialogs_have_separate_access_and_only_source_can_read_code(): void
    {
        [$staff, $primary, $source, $candidate, $service, $check, $first, $second] = $this->fixture();
        $outsider = User::factory()->create();
        $this->assertNotSame($first->id, $second->id);
        $this->assertTrue($service->canRead($staff, $first));
        $this->assertTrue($service->canRead($staff, $second));
        $this->assertTrue($service->canRead($primary, $first));
        $this->assertFalse($service->canRead($primary, $second));
        $this->assertFalse($service->canRead($source, $first));
        $this->assertTrue($service->canRead($source, $second));
        $this->assertFalse($service->canRead($outsider, $first));
        $this->assertFalse($service->canRead($outsider, $second));
        $code = $service->codeFor($source, $second);
        $this->assertMatchesRegularExpression('/^[0-9]{6}$/', $code);
        $this->assertNull($service->codeFor($staff, $second));
        $this->assertNull($service->codeFor($primary, $second));
        $this->assertNull($service->codeFor($source, $first));
        $this->assertArrayNotHasKey('code', $check->toArray());
        $this->assertNotSame($code, DB::table('user_duplicate_verifications')->where('id', $check->id)->value('code'));
        $this->assertStringNotContainsString($code, json_encode($first->events()->get()));
        $this->assertStringNotContainsString($code, json_encode($second->events()->get()));
        $this->assertSame(['changed' => true, 'access_changed' => false], (new ConversationChangedBroadcast('duplicate', $second->id))->broadcastWith());
    }

    public function test_confirmation_is_single_use_and_never_merges_accounts(): void
    {
        [$staff, $primary, $source, $candidate, $service, $check, $first, $second] = $this->fixture();
        $code = $service->codeFor($source, $second);
        $this->forbidden(fn () => $service->confirm($staff, $first, $code));
        $this->forbidden(fn () => $service->confirm($source, $first, $code));
        $this->forbidden(fn () => $service->confirm($primary, $second, $code));
        $this->assertTrue($service->confirm($primary, $first, $code));
        $this->assertSame('confirmed', $check->fresh()->status);
        $this->assertNull($check->fresh()->code);
        $this->assertFalse($service->confirm($primary, $first, $code));
        $this->assertNull($source->fresh()->canonical_user_id);
        $this->assertSame(UserDuplicateStatusEnum::PENDING, $candidate->fresh()->status);
        $this->assertSame(1, $first->events()->where('action', 'duplicate_check_confirmed')->count());
        $this->assertSame(1, $second->events()->where('action', 'duplicate_check_confirmed')->count());
    }

    public function test_messages_are_independent_and_secret_is_not_a_message(): void
    {
        [$staff, $primary, $source, $candidate, $service, $check, $first, $second] = $this->fixture();
        $service->send($primary, $first, 'My old account.');
        $service->send($source, $second, 'Please check this request.');
        $service->send($staff, $second, 'Thank you.');
        $this->forbidden(fn () => $service->send($source, $first, 'Not allowed.'));
        $this->forbidden(fn () => $service->send($primary, $first, $service->codeFor($source, $second)), 422);
        $this->assertSame(['My old account.'], $first->messages()->pluck('body')->all());
        $this->assertSame(['Please check this request.', 'Thank you.'], $second->messages()->pluck('body')->all());
        app(ResolveUserDuplicateHandler::class)->reject($candidate, $staff, 'Not duplicates');
        $this->assertFalse($service->canWrite($primary, $first));
        $this->assertTrue($service->canRead($primary, $first));
        $this->assertNull($service->codeFor($source, $second));
        $this->forbidden(fn () => $service->send($primary, $first, 'Closed.'));
    }

    public function test_attempt_limit_expiry_resend_and_cancel(): void
    {
        [$staff, $primary, $source, $candidate, $service, $check, $first, $second] = $this->fixture();
        $code = $service->codeFor($source, $second);
        $wrong = $code === '111111' ? '222222' : '111111';
        for ($i = 0; $i < 5; $i++) {
            $this->assertFalse($service->confirm($primary, $first, $wrong));
        }
        $this->assertSame('exhausted', $check->fresh()->status);
        $this->assertFalse($service->confirm($primary, $first, $code));
        $this->assertNull($service->codeFor($source, $second));
        $this->travel(2)->minutes();
        $service->start($staff, $candidate, $primary->id);
        $this->assertSame('pending', $check->fresh()->status);
        $this->assertSame(2, RequestThread::query()->where('subject_id', $candidate->id)->whereIn('type', [Conversation::PRIMARY, Conversation::SOURCE])->count());
        $this->travel(25)->hours();
        $this->assertNull($service->codeFor($source, $second));
        $service->start($staff, $candidate, $primary->id);
        $service->cancel($staff, $candidate);
        $this->assertSame('cancelled', $check->fresh()->status);
        $this->assertNull($check->fresh()->code);
    }

    public function test_http_state_and_filament_show_separate_authorized_views(): void
    {
        $this->withoutVite();
        [$staff, $primary, $source, $candidate, $service, $check, $first, $second] = $this->fixture();
        $code = $service->codeFor($source, $second);
        $url = fn (RequestThread $thread): string => route('account.notifications.threads.duplicate-verification.state', $thread);
        $this->actingAs($primary)->getJson($url($first))->assertOk()
            ->assertJsonPath('can_confirm', true)->assertJsonPath('code', null);
        $this->getJson($url($second))->assertForbidden();
        config()->set('themes.active', 'mskba_app');
        View::replaceNamespace('theme', resource_path('themes/mskba_app/views'));
        app()->forgetInstance(ThemeResolver::class);
        $this->get(route('account.notifications.threads.duplicate-verification', $first))
            ->assertOk()->assertSee('data-duplicate-chat', false)->assertDontSee($code);
        $this->get(route('account.notifications.threads.duplicate-verification', $second))->assertForbidden();

        $this->actingAs($source)->getJson($url($first))->assertForbidden();
        $this->getJson($url($second))->assertOk()->assertJsonPath('code', $code)->assertHeader('Cache-Control', 'no-store, private');
        $this->actingAs($staff)->getJson($url($second))->assertOk()->assertJsonPath('code', null);
        $this->getJson($url($first))->assertOk()->assertJsonPath('code', null);
        Filament::setCurrentPanel(Filament::getPanel('backoffice'));
        $this->get(UserDuplicateResource::getUrl('verification', ['record' => $candidate]))
            ->assertOk()->assertSee('primary_fixture')->assertSee('source_fixture')->assertDontSee($code);
        $this->actingAs($primary)->postJson(route('account.notifications.threads.duplicate-verification.confirm', $first), ['code' => $code])
            ->assertOk()->assertJsonPath('confirmed', true);
        $this->assertSame(UserDuplicateStatusEnum::PENDING, $candidate->fresh()->status);
        $this->assertNull($source->fresh()->canonical_user_id);
        $this->assertCount(1, $service->cards($primary));
        $this->assertCount(1, $service->cards($source));
        $this->assertCount(2, $service->cards($staff));
    }

    public function test_notifications_do_not_contain_code_and_resolution_erases_it(): void
    {
        [$staff, $primary, $source, $candidate, $service, $check, $first, $second] = $this->fixture();
        $code = $service->codeFor($source, $second);
        $this->assertDatabaseHas('user_notifications', ['user_id' => $primary->id, 'action_url' => route('account.notifications.threads.duplicate-verification', $first)]);
        $this->assertDatabaseHas('user_notifications', ['user_id' => $source->id, 'action_url' => route('account.notifications.threads.duplicate-verification', $second)]);
        $this->assertStringNotContainsString($code, json_encode(DB::table('user_notifications')->get()));
        app(ResolveUserDuplicateHandler::class)->reject($candidate, $staff, 'Not duplicates');
        $this->assertSame('closed', $check->fresh()->status);
        $this->assertNull($check->fresh()->code);
        $this->assertFalse($service->canWrite($source, $second));
        $this->assertSame(1, $first->events()->where('action', 'duplicate_check_closed')->count());
        $this->assertSame(1, $second->events()->where('action', 'duplicate_check_closed')->count());
    }

    public function test_merge_closes_both_dialogs_and_preserves_history(): void
    {
        [$staff, $primary, $source, $candidate, $service, $check, $first, $second] = $this->fixture();
        $primary->forceFill(['password' => 'Fixture#Pass123'])->save();
        $service->send($primary, $first, 'My old account.');
        $service->send($source, $second, 'Please check this request.');
        app(ResolveUserDuplicateHandler::class)->merge($candidate, $primary->id, $staff);

        $this->assertSame(UserDuplicateStatusEnum::MERGED, $candidate->fresh()->status);
        $this->assertSame('closed', $check->fresh()->status);
        $this->assertNull($check->fresh()->code);
        $this->assertFalse($service->canWrite($primary, $first));
        $this->assertFalse($service->canWrite($staff, $second));
        $this->assertTrue($service->canRead($staff, $first));
        $this->assertTrue($service->canRead($staff, $second));
        $this->assertSame(['My old account.'], $first->messages()->pluck('body')->all());
        $this->assertSame(['Please check this request.'], $second->messages()->pluck('body')->all());
    }
}
