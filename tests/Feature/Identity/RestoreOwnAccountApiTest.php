<?php

namespace Tests\Feature\Identity;

use App\Modules\Contact\Domain\Enums\ContactTypeEnum;
use App\Modules\Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

final class RestoreOwnAccountApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_legacy_self_deleted_identity_cannot_restore_through_public_api(): void
    {
        Mail::fake();
        $user = User::factory()->create();
        $user->contacts()->create([
            'type' => ContactTypeEnum::EMAIL,
            'value' => 'restore-mskba@example.org',
            'verified_at' => now(),
            'is_primary' => true,
        ]);
        $alias = User::factory()->create(['canonical_user_id' => $user->id]);
        // Represent accounts deleted before #1190 without changing historical data.
        $user->forceFill(['self_deleted_at' => now()])->save();
        $alias->delete();
        $user->delete();

        $this->postJson(route('api.v1.account.restore.request'), [
            'contact' => 'restore-mskba@example.org',
        ])->assertStatus(410);
        $this->postJson(route('api.v1.account.restore.confirm'), [
            'contact' => 'restore-mskba@example.org',
            'code' => '123456',
        ])->assertStatus(410);

        Mail::assertNothingSent();
        $this->assertSoftDeleted('users', ['id' => $user->id]);
        $this->assertSoftDeleted('users', ['id' => $alias->id]);
        $this->assertNotNull(User::withTrashed()->findOrFail($user->id)->self_deleted_at);
    }

    public function test_disabled_endpoints_do_not_enumerate_accounts(): void
    {
        Mail::fake();
        $user = User::factory()->create();
        $user->contacts()->create([
            'type' => ContactTypeEnum::EMAIL,
            'value' => 'restore-mskba@example.org',
            'verified_at' => now(),
        ]);
        $user->delete();

        foreach (['restore-mskba@example.org', 'unknown-mskba@example.org', 'invalid'] as $contact) {
            $this->postJson(route('api.v1.account.restore.request'), [
                'contact' => $contact,
            ])->assertStatus(410)->assertExactJson([
                'message' => 'Самостоятельное восстановление аккаунта недоступно.',
            ]);
            $this->postJson(route('api.v1.account.restore.confirm'), [
                'contact' => $contact,
                'code' => '123456',
            ])->assertStatus(410)->assertExactJson([
                'message' => 'Самостоятельное восстановление аккаунта недоступно.',
            ]);
        }

        Mail::assertNothingSent();
        $this->assertSoftDeleted('users', ['id' => $user->id]);
    }
}
