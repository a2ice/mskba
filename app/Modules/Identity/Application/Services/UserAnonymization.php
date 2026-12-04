<?php

namespace App\Modules\Identity\Application\Services;

use App\Modules\Contact\Domain\Models\Contact;
use App\Modules\Contact\Domain\Models\ContactVerification;
use App\Modules\Identity\Domain\Exceptions\UserCannotBeChangedException;
use App\Modules\Identity\Domain\Models\Participation\PlayerProfile;
use App\Modules\Identity\Domain\Models\Profile;
use App\Modules\Identity\Domain\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/**
 * Staged core of irreversible identity scrubbing. Caller holds the user and
 * contact ownership locks. The administrative action is deliberately hidden
 * until the remaining private media and derived data cleanup is reviewed.
 */
final class UserAnonymization
{
    public function assertPrepared(User $user): void
    {
        $this->assertLockedDeleted($user);
        $profileIds = DB::table('profiles')->where('user_id', $user->id)->lockForUpdate()->pluck('id');
        // Until storage cleanup is implemented, never report final deletion of
        // an account whose personal photos or generation results are still stored.
        if (DB::table('media')->where(function ($query) use ($profileIds, $user): void {
            $query->where(fn ($q) => $q->whereIn('mediable_type', ['profile', Profile::class])->whereIn('mediable_id', $profileIds))
                ->orWhere(fn ($q) => $q->whereIn('mediable_type', ['user', User::class])->where('mediable_id', $user->id));
        })->exists() || DB::table('player_character_generations')->where('user_id', $user->id)->exists()
            || DB::table('profile_change_requests')->where('user_id', $user->id)->exists()) {
            throw new UserCannotBeChangedException('Окончательное удаление временно недоступно: требуется очистка личных медиа или данных профиля.', 409);
        }
        if (DB::table('contacts')->where('contactable_type', User::class)->where('contactable_id', $user->id)->exists()) {
            throw new UserCannotBeChangedException('Требуется проверка устаревших личных контактов.', 409);
        }
    }

    public function scrubLocked(User $user): void
    {
        $this->assertPrepared($user);
        $id = (int) $user->id;
        $now = now();
        $identifier = $this->reserveIdentifiers($user);
        $profiles = DB::table('profiles')->where('user_id', $id)->pluck('id');
        $players = DB::table('player_profiles')->where('user_id', $id)->lockForUpdate()->pluck('id');
        $contacts = DB::table('contacts')->where('contactable_type', 'user')->where('contactable_id', $id)->lockForUpdate()->pluck('id');
        $verifications = DB::table('contact_verifications')->whereIn('contact_id', $contacts)->lockForUpdate()->pluck('id');

        // Direct updates avoid writing the original PII back into audit events.
        // Preserve row IDs and all business relationships.
        DB::table('profiles')->whereIn('id', $profiles)->update([
            'first_name' => 'deleted', 'last_name' => 'deleted', 'middle_name' => 'deleted',
            'gender' => null, 'birth_date' => null, 'updated_at' => $now,
        ]);
        DB::table('player_profiles')->whereIn('id', $players)->update([
            'height_cm' => null, 'weight_kg' => null, 'body_type' => null,
            'experience_started_year' => null, 'comment' => null, 'extra' => null, 'updated_at' => $now,
        ]);
        DB::table('player_profile_positions')->whereIn('player_profile_id', $players)->delete();
        DB::table('player_self_assessments')->whereIn('player_profile_id', $players)->update([
            'stamina' => null, 'speed' => null, 'ball_handling' => null, 'passing' => null,
            'close_range_shooting' => null, 'mid_range_shooting' => null, 'long_range_shooting' => null,
            'defense' => null, 'rebounding' => null, 'basketball_iq' => null, 'updated_at' => $now,
        ]);
        foreach ($contacts as $contactId) {
            DB::table('contacts')->where('id', $contactId)->update([
                'value' => 'deleted_'.$contactId, 'label' => null, 'comment' => null, 'meta' => null,
                'verified_at' => null, 'ownership_reserved' => false, 'is_primary' => false,
                'is_public' => false, 'is_rental_contact' => false,
                'deleted_at' => $now, 'updated_at' => $now,
            ]);
        }
        DB::table('contact_verifications')->whereIn('id', $verifications)->update([
            'sent_to' => 'deleted', 'code_hash' => null, 'meta' => null, 'updated_at' => $now,
        ]);
        DB::table('user_fingerprint_user')->where('user_id', $id)->delete();
        DB::table('user_consents')->where('user_id', $id)->update([
            'ip_address' => null, 'user_agent' => null, 'payload' => null, 'updated_at' => $now,
        ]);
        DB::table('user_consents')->where('user_id', $id)->whereNull('revoked_at')->update(['revoked_at' => $now]);
        $user->tokens()->delete();

        foreach ([
            User::class => [$id], Profile::class => $profiles, PlayerProfile::class => $players,
            Contact::class => $contacts, ContactVerification::class => $verifications,
        ] as $type => $ids) {
            DB::table('audit_logs')->where('auditable_type', $type)->whereIn('auditable_id', $ids)
                ->update(['old_values' => '[]', 'new_values' => '[]', 'metadata' => '[]']);
        }

        DB::table('users')->where('id', $id)->update([
            'username' => $identifier, 'nickname' => $identifier,
            'password' => null, 'password_updated_at' => null, 'is_temporary_password' => false,
            'remember_token' => null, 'first_logged_in_at' => null, 'registration_channel' => null,
            'personal_data_distribution_required_at' => null, 'personal_data_distribution_setup_completed_at' => null,
            'staff_title' => null, 'default_event_cost_comment' => null, 'default_event_time_comment' => null,
            'homepage_preference' => null, 'design_theme_id' => null,
            'status' => 'blocked', 'system_role' => 'user', 'anonymized_at' => $now, 'updated_at' => $now,
        ]);
    }

    private function reserveIdentifiers(User $user): string
    {
        $old = collect([$user->username, $user->nickname])
            ->filter(fn ($value) => is_string($value) && trim($value) !== '')
            ->map(fn (string $value): string => mb_strtolower(trim($value)))->unique()->sort()->values();
        foreach ($old as $identifier) {
            if (DB::getDriverName() === 'pgsql') {
                // Same lock namespace as the existing identifier assignment trigger.
                DB::select("SELECT pg_advisory_xact_lock(hashtextextended('user-identifier:' || ?, 0))", [$identifier]);
            }
            DB::table('reserved_usernames')->insertOrIgnore(['identifier' => $identifier]);
        }
        $candidate = 'deleted_'.$user->id;
        // A historic account may predate the reserved prefix. Never overwrite it.
        for ($attempt = 0; $attempt < 5; $attempt++) {
            if (! DB::table('reserved_usernames')->where('identifier', $candidate)->exists()
                && ! DB::table('users')->where('id', '!=', $user->id)
                    ->where(fn ($q) => $q->whereRaw('LOWER(username) = ?', [$candidate])
                        ->orWhereRaw('LOWER(nickname) = ?', [$candidate]))->exists()) {
                return $candidate;
            }
            $candidate = 'deleted_'.substr((string) $user->id, 0, 13).'_'.Str::lower(Str::random(8));
        }
        throw new UserCannotBeChangedException('Не удалось выделить технический идентификатор.', 409);
    }

    private function assertLockedDeleted(User $user): void
    {
        if (DB::transactionLevel() === 0 || ! $user->trashed() || $user->isAnonymized()) {
            throw new LogicException('Anonymization requires a locked, soft-deleted identity.');
        }
    }
}
