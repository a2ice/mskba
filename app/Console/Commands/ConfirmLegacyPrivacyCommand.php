<?php

namespace App\Console\Commands;

use App\Modules\Identity\Application\DTO\PrivacyConsentDTO;
use App\Modules\Identity\Application\UseCases\UpdatePersonalDataDistributionConsentHandler;
use App\Modules\Identity\Domain\Enums\UserPrivacySettingTypeEnum as Type;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Identity\Domain\Models\UserConsent;
use App\Modules\Identity\Domain\Models\UserPrivacySetting;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class ConfirmLegacyPrivacyCommand extends Command
{
    protected $signature = 'identity:privacy-confirm-legacy
        {--user-id=* : Optional restriction to a subset of accounts}
        {--all-confirmed : Attest that the retained permission covers every account selected in bulk}
        {--accepted-at= : Actual acceptance time in ISO 8601 with timezone}
        {--document-version= : Version of the document actually accepted}
        {--evidence-reference= : Reference to retained evidence, not its personal contents}
        {--public-type=* : Explicit categories accepted for public distribution}
        {--all-public-types : Permission explicitly covers all public categories}
        {--open-interactions : The users also requested open search, messaging and invitations}
        {--apply : Write changes; default is a read-only preview}';

    protected $description = 'Record documented permissions for eligible legacy accounts without replacing existing choices';

    public function handle(UpdatePersonalDataDistributionConsentHandler $handler): int
    {
        $ids = array_unique($this->option('user-id'));
        $version = (string) $this->option('document-version');
        $reference = trim((string) $this->option('evidence-reference'));
        $rawDate = (string) $this->option('accepted-at');
        $types = array_unique($this->option('public-type'));
        $knownTypes = array_column(Type::distributionTypes(), 'value');
        if ($this->option('all-public-types')) {
            if ($types !== []) {
                $this->error('Use --all-public-types or --public-type, not both.');

                return self::FAILURE;
            }
            $types = $knownTypes;
        }

        if (collect($ids)->contains(fn ($id) => ! ctype_digit((string) $id) || (int) $id < 1)
            || $types === [] || array_diff($types, $knownTypes) !== []
            || $reference === '' || strlen($reference) > 255
            || $version === '' || $version !== (string) config('legal.personal_data_distribution_consent_version')
            || ! preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2})$/D', $rawDate)) {
            $this->error('Provide accepted public categories, current document version, actual acceptance timestamp and retained evidence reference; IDs are optional.');

            return self::FAILURE;
        }

        try {
            $acceptedAt = CarbonImmutable::parse($rawDate);
        } catch (\Exception) {
            $this->error('Invalid acceptance timestamp.');

            return self::FAILURE;
        }

        if ($acceptedAt->isFuture()) {
            $this->error('Acceptance cannot be in the future.');

            return self::FAILURE;
        }

        $selected = array_map(fn (string $type): Type => Type::from($type), $types);
        $options = $this->option('open-interactions') ? [
            Type::DISCOVERABILITY->value => 'everyone',
            Type::MESSAGES->value => 'everyone',
            Type::GROUP_INVITATIONS->value => 'everyone',
        ] : [];
        $apply = (bool) $this->option('apply');
        $bulk = $ids === [];
        if ($bulk && $apply && ! $this->option('all-confirmed')) {
            $this->error('Bulk apply requires --all-confirmed: retained evidence must cover every selected account.');

            return self::FAILURE;
        }

        $candidates = $bulk
            ? User::query()
                ->whereNull('canonical_user_id')
                ->whereNull('anonymized_at')
                ->where('status', '!=', 'blocked')
                ->where('system_role', '!=', 'system')
                ->whereNotNull('personal_data_distribution_required_at')
                ->whereNull('personal_data_distribution_setup_completed_at')
                ->where('created_at', '<=', $acceptedAt)
                ->whereExists(fn ($query) => $query->selectRaw('1')->from('user_notifications')
                    ->whereColumn('user_notifications.user_id', 'users.id')
                    ->where('payload->source', 'identity.privacy_review_required'))
                ->select('users.id')
                ->lazyById(200)
                ->pluck('id')
            : $ids;
        $eligible = 0;
        $skipped = 0;

        foreach ($candidates as $id) {
            $processed = DB::transaction(function () use ($id, $handler, $selected, $options, $acceptedAt, $version, $reference, $apply): bool {
                $user = User::query()->whereKey((int) $id)
                    ->whereNull('canonical_user_id')
                    ->whereNull('anonymized_at')
                    ->where('status', '!=', 'blocked')
                    ->where('system_role', '!=', 'system')
                    ->whereNotNull('personal_data_distribution_required_at')
                    ->whereNull('personal_data_distribution_setup_completed_at')
                    ->lockForUpdate()->first();

                if ($user === null || $acceptedAt->lt($user->created_at)) {
                    return false;
                }

                $notice = DB::table('user_notifications')->where('user_id', $user->id)
                    ->where('payload->source', 'identity.privacy_review_required')
                    ->oldest('created_at')->value('created_at');

                if ($notice === null || $user->consents()
                    ->where('type', UserConsent::TYPE_PERSONAL_DATA_DISTRIBUTION)->exists()) {
                    return false;
                }

                $settings = $user->privacySettings()->get();
                $settingIds = $settings->modelKeys();

                // Prefer skipping an account to overwriting an ambiguous prior choice.
                if ($settings->contains(fn (UserPrivacySetting $setting): bool =>
                    $setting->admin_public_access || $setting->updated_at?->gt(CarbonImmutable::parse($notice)))
                    || DB::table('user_privacy_setting_allowed_users')->whereIn('privacy_setting_id', $settingIds)->exists()
                    || DB::table('audit_logs')->where('auditable_type', UserPrivacySetting::class)
                        ->whereIn('auditable_id', $settingIds)->exists()
                    || DB::table('audit_logs')->where('auditable_type', User::class)
                        ->where('auditable_id', $user->id)->where('event', 'admin_user_privacy_changed')->exists()) {
                    return false;
                }

                if ($apply) {
                    $handler->handle($user, $selected, new PrivacyConsentDTO(
                        documentVersion: $version,
                        acceptedAt: $acceptedAt,
                        source: 'admin_confirmed',
                        ipAddress: null,
                        userAgent: null,
                    ), $options);

                    $consent = $user->consents()->where('type', UserConsent::TYPE_PERSONAL_DATA_DISTRIBUTION)
                        ->whereNull('revoked_at')->sole();
                    $payload = $consent->payload;
                    $payload['evidence_reference'] = $reference;
                    $payload['recorded_at'] = now()->toIso8601String();
                    $consent->update(['payload' => $payload]);
                }

                return true;
            }, 3);

            if ($processed) {
                $eligible++;
            } else {
                $skipped++;
            }
        }

        $this->info(($apply ? 'Updated' : 'Eligible (preview only)').": {$eligible}; skipped: {$skipped}.");

        return $bulk || $skipped === 0 ? self::SUCCESS : self::FAILURE;
    }
}
