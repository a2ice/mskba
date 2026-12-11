<?php

namespace App\Console\Commands;

use App\Modules\Identity\Domain\Enums\UserPrivacySettingTypeEnum as Type;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Identity\Domain\Models\UserConsent;
use App\Modules\Identity\Domain\Models\UserPrivacySetting;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class AuditPrivacyDefaultsCommand extends Command
{
    protected $signature = 'identity:privacy-defaults-audit {--json : Output aggregate JSON}';

    protected $description = 'Read-only inventory of privacy choices, consent history and legacy onboarding';

    public function handle(): int
    {
        $report = [
            'accounts' => 0,
            'onboarding' => ['completed' => 0, 'pending' => 0, 'not_required' => 0],
            'with_setting_audit' => 0,
            'with_admin_audit' => 0,
            'with_consent_history' => 0,
            'pending_with_legacy_notice' => 0,
            'pending_with_legacy_notice_without_recorded_history' => 0,
            'settings' => [],
        ];

        foreach (Type::cases() as $type) {
            $report['settings'][$type->value] = [
                'missing' => 0, 'everyone' => 0, 'nobody' => 0,
                'selected_users' => 0, 'my_connections' => 0, 'other' => 0,
            ];
        }

        // Only aggregate counts leave the database process. No personal values,
        // consent payloads or individual user identifiers are printed.
        DB::table('users')
            ->select('id', 'personal_data_distribution_required_at', 'personal_data_distribution_setup_completed_at')
            ->whereNull('deleted_at')
            ->whereNull('canonical_user_id')
            ->whereNull('anonymized_at')
            ->where('status', '!=', 'blocked')
            ->where('system_role', '!=', 'system')
            ->chunkById(200, function ($users) use (&$report): void {
                $ids = $users->pluck('id');
                $settings = DB::table('user_privacy_settings')
                    ->whereIn('user_id', $ids)
                    ->get(['id', 'user_id', 'type', 'visibility']);
                $byUser = $settings->groupBy('user_id');

                $settingAudit = DB::table('audit_logs')
                    ->where('auditable_type', UserPrivacySetting::class)
                    ->whereIn('auditable_id', $settings->pluck('id'))
                    ->distinct()->pluck('auditable_id')->mapWithKeys(fn ($id) => [$id => true]);

                $adminAudit = DB::table('audit_logs')
                    ->where('auditable_type', User::class)
                    ->where('event', 'admin_user_privacy_changed')
                    ->whereIn('auditable_id', $ids)
                    ->distinct()->pluck('auditable_id')->mapWithKeys(fn ($id) => [$id => true]);

                $consentHistory = DB::table('user_consents')
                    ->whereIn('user_id', $ids)
                    ->where('type', UserConsent::TYPE_PERSONAL_DATA_DISTRIBUTION)
                    ->distinct()->pluck('user_id')->mapWithKeys(fn ($id) => [$id => true]);

                $legacyNotice = DB::table('user_notifications')
                    ->whereIn('user_id', $ids)
                    ->where('payload->source', 'identity.privacy_review_required')
                    ->distinct()->pluck('user_id')->mapWithKeys(fn ($id) => [$id => true]);

                foreach ($users as $user) {
                    $report['accounts']++;
                    $state = $user->personal_data_distribution_setup_completed_at !== null
                        ? 'completed'
                        : ($user->personal_data_distribution_required_at !== null ? 'pending' : 'not_required');
                    $report['onboarding'][$state]++;

                    $rows = $byUser->get($user->id, collect())->keyBy('type');
                    $hasSettingAudit = $rows->contains(fn ($row) => $settingAudit->has($row->id));
                    $hasAdminAudit = $adminAudit->has($user->id);
                    $hasConsentHistory = $consentHistory->has($user->id);

                    $report['with_setting_audit'] += (int) $hasSettingAudit;
                    $report['with_admin_audit'] += (int) $hasAdminAudit;
                    $report['with_consent_history'] += (int) $hasConsentHistory;

                    if ($state === 'pending' && $legacyNotice->has($user->id)) {
                        $report['pending_with_legacy_notice']++;
                        if (! $hasSettingAudit && ! $hasAdminAudit && ! $hasConsentHistory) {
                            $report['pending_with_legacy_notice_without_recorded_history']++;
                        }
                    }

                    foreach (Type::cases() as $type) {
                        $mode = $rows->get($type->value)?->visibility ?? 'missing';
                        if (! array_key_exists($mode, $report['settings'][$type->value])) {
                            $mode = 'other';
                        }
                        $report['settings'][$type->value][$mode]++;
                    }
                }
            });

        $report['limitations'] = [
            'Missing audit history does not prove a setting was never chosen.',
            'Setting counts describe stored values, not effective public access.',
            'Legacy notices indicate previous lockdown, not permission to reopen.',
            'No settings, consents, onboarding flags or other records were modified.',
        ];

        if ($this->option('json')) {
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        } else {
            $this->table(['Metric', 'Count'], [
                ['Accounts', $report['accounts']],
                ...collect($report['onboarding'])->map(fn ($count, $state) => ["Onboarding: ".$state, $count])->values()->all(),
                ['Setting audit', $report['with_setting_audit']],
                ['Admin audit', $report['with_admin_audit']],
                ['Consent history', $report['with_consent_history']],
                ['Pending with legacy notice', $report['pending_with_legacy_notice']],
                ['Pending with legacy notice, no recorded history', $report['pending_with_legacy_notice_without_recorded_history']],
            ]);
            $this->table(
                ['Type', 'Missing', 'Everyone', 'Nobody', 'Selected users', 'My connections', 'Other'],
                collect($report['settings'])->map(fn ($counts, $type) => [$type, ...array_values($counts)])->values()->all(),
            );
            foreach ($report['limitations'] as $limitation) {
                $this->comment($limitation);
            }
        }

        return self::SUCCESS;
    }
}
