<?php

namespace Tests\Feature\Identity;

use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Enums\UserSystemRoleEnum;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Identity\Domain\Models\UserPrivacySetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class AuditPrivacyDefaultsCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_inventory_distinguishes_legacy_lockdown_from_completed_choice_without_writing(): void
    {
        $legacy = User::factory()->create([
            'status' => UserStatusEnum::CONFIRMED,
            'system_role' => UserSystemRoleEnum::USER,
            'personal_data_distribution_required_at' => null,
            'personal_data_distribution_setup_completed_at' => null,
        ]);
        $migration = require database_path('migrations/2026_09_19_160000_lock_legacy_user_privacy_and_notify.php');
        $migration->up();

        $chosen = User::factory()->create([
            'status' => UserStatusEnum::CONFIRMED,
            'system_role' => UserSystemRoleEnum::USER,
            'personal_data_distribution_required_at' => now(),
            'personal_data_distribution_setup_completed_at' => now(),
        ]);
        UserPrivacySetting::query()->create([
            'user_id' => $chosen->id,
            'type' => 'messages',
            'visibility' => 'nobody',
        ]);

        $before = DB::table('user_privacy_settings')->orderBy('id')->get()->toArray();
        $this->assertSame(0, Artisan::call('identity:privacy-defaults-audit', ['--json' => true]));
        $report = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertGreaterThanOrEqual(1, $report['onboarding']['completed']);
        $this->assertGreaterThanOrEqual(1, $report['pending_with_legacy_notice_without_recorded_history']);
        $this->assertGreaterThanOrEqual(2, $report['settings']['messages']['nobody']);
        $this->assertEquals($before, DB::table('user_privacy_settings')->orderBy('id')->get()->toArray());
        $this->assertNull($legacy->refresh()->personal_data_distribution_setup_completed_at);
        $this->assertNotNull($chosen->refresh()->personal_data_distribution_setup_completed_at);
    }
}
