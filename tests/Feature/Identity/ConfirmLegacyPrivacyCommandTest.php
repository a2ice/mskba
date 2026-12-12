<?php

namespace Tests\Feature\Identity;

use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Enums\UserSystemRoleEnum;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Identity\Domain\Models\UserConsent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class ConfirmLegacyPrivacyCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_explicitly_authorized_legacy_account_is_changed_and_evidence_is_preserved(): void
    {
        $legacy = $this->legacyUser();
        $other = $this->legacyUser();
        $chosen = $this->legacyUser();
        $migration = require database_path('migrations/2026_09_19_160000_lock_legacy_user_privacy_and_notify.php');
        $migration->up();
        $chosen->forceFill(['personal_data_distribution_setup_completed_at' => now()])->save();

        $date = now()->startOfSecond();
        $arguments = [
            '--user-id' => [(string) $legacy->id],
            '--accepted-at' => $date->toIso8601String(),
            '--document-version' => (string) config('legal.personal_data_distribution_consent_version'),
            '--evidence-reference' => 'test-confirmation-01',
            '--public-type' => ['profile', 'avatar'],
            '--open-interactions' => true,
        ];

        $this->artisan('identity:privacy-confirm-legacy', $arguments)->assertSuccessful();
        $this->assertNull($legacy->refresh()->personal_data_distribution_setup_completed_at);
        $this->assertFalse($legacy->consents()->where('type', UserConsent::TYPE_PERSONAL_DATA_DISTRIBUTION)->exists());

        $this->artisan('identity:privacy-confirm-legacy', [...$arguments, '--apply' => true])->assertSuccessful();

        $consent = $legacy->consents()->where('type', UserConsent::TYPE_PERSONAL_DATA_DISTRIBUTION)->sole();
        $this->assertSame('admin_confirmed', $consent->source);
        $this->assertTrue($consent->accepted_at->equalTo($date));
        $this->assertSame('test-confirmation-01', $consent->payload['evidence_reference']);
        $this->assertEqualsCanonicalizing(['profile', 'avatar'], $consent->payload['allowed_types']);
        $this->assertNotNull($legacy->refresh()->personal_data_distribution_setup_completed_at);
        $this->assertNull($other->refresh()->personal_data_distribution_setup_completed_at);
        $this->assertDatabaseHas('user_privacy_settings', [
            'user_id' => $legacy->id, 'type' => 'messages', 'visibility' => 'everyone',
        ]);
        $this->assertDatabaseHas('user_privacy_settings', [
            'user_id' => $legacy->id, 'type' => 'contacts', 'visibility' => 'nobody',
        ]);

        $this->artisan('identity:privacy-confirm-legacy', [...$arguments, '--apply' => true])->assertFailed();
        $this->assertSame(1, $legacy->consents()->where('type', UserConsent::TYPE_PERSONAL_DATA_DISTRIBUTION)->count());

        $this->artisan('identity:privacy-confirm-legacy', [
            ...$arguments, '--user-id' => [(string) $chosen->id], '--apply' => true,
        ])->assertFailed();
        $this->assertFalse($chosen->consents()->where('type', UserConsent::TYPE_PERSONAL_DATA_DISTRIBUTION)->exists());

        // A post-lockdown setting edit must be protected even without model audit.
        DB::table('user_privacy_settings')->where('user_id', $other->id)
            ->where('type', 'messages')->update(['updated_at' => now()->addSecond()]);
        $this->artisan('identity:privacy-confirm-legacy', [
            ...$arguments, '--user-id' => [(string) $other->id], '--apply' => true,
        ])->assertFailed();
        $this->assertNull($other->refresh()->personal_data_distribution_setup_completed_at);
    }

    public function test_bulk_selection_requires_documented_scope_and_preserves_existing_choices(): void
    {
        $first = $this->legacyUser();
        $second = $this->legacyUser();
        $chosen = $this->legacyUser();
        $edited = $this->legacyUser();
        $migration = require database_path('migrations/2026_09_19_160000_lock_legacy_user_privacy_and_notify.php');
        $migration->up();
        $chosen->forceFill(['personal_data_distribution_setup_completed_at' => now()])->save();
        DB::table('user_privacy_settings')->where('user_id', $edited->id)
            ->where('type', 'messages')->update(['updated_at' => now()->addSecond()]);
        $newUser = $this->legacyUser();
        // An unfinished account with no privacy rows or historical notification
        // is equally eligible; notification delivery is not a selection rule.
        $withoutNotice = $this->legacyUser();
        $withoutNotice->forceFill(['personal_data_distribution_required_at' => now()])->save();
        DB::table('user_privacy_settings')->where('user_id', $withoutNotice->id)->delete();
        DB::table('user_notifications')->where('user_id', $withoutNotice->id)
            ->where('payload->source', 'identity.privacy_review_required')->delete();

        $arguments = [
            '--accepted-at' => now()->startOfSecond()->toIso8601String(),
            '--document-version' => (string) config('legal.personal_data_distribution_consent_version'),
            '--evidence-reference' => 'test-documented-group-confirmation',
            '--all-public-types' => true,
            '--open-interactions' => true,
        ];
        $this->artisan('identity:privacy-confirm-legacy', $arguments)->assertSuccessful();
        $this->artisan('identity:privacy-confirm-legacy', [...$arguments, '--apply' => true])->assertFailed();
        $this->assertNull($first->refresh()->personal_data_distribution_setup_completed_at);

        $this->artisan('identity:privacy-confirm-legacy', [
            ...$arguments, '--all-confirmed' => true, '--apply' => true,
        ])->assertSuccessful();

        foreach ([$first, $second, $withoutNotice] as $user) {
            $consent = $user->consents()->where('type', UserConsent::TYPE_PERSONAL_DATA_DISTRIBUTION)->sole();
            $this->assertSame('admin_confirmed', $consent->source);
            $this->assertEqualsCanonicalizing(
                array_column(\App\Modules\Identity\Domain\Enums\UserPrivacySettingTypeEnum::distributionTypes(), 'value'),
                $consent->payload['allowed_types'],
            );
            $this->assertNotNull($user->refresh()->personal_data_distribution_setup_completed_at);
        }
        foreach ([$chosen, $edited, $newUser] as $user) {
            $this->assertFalse($user->consents()->where('type', UserConsent::TYPE_PERSONAL_DATA_DISTRIBUTION)->exists());
        }

        $this->artisan('identity:privacy-confirm-legacy', [
            ...$arguments, '--all-confirmed' => true, '--apply' => true,
        ])->assertSuccessful();
        $this->assertSame(1, $first->consents()->where('type', UserConsent::TYPE_PERSONAL_DATA_DISTRIBUTION)->count());
    }

    private function legacyUser(): User
    {
        return User::factory()->create([
            'status' => UserStatusEnum::CONFIRMED,
            'system_role' => UserSystemRoleEnum::USER,
            'created_at' => now()->subDays(2),
            'personal_data_distribution_required_at' => null,
            'personal_data_distribution_setup_completed_at' => null,
        ]);
    }
}
