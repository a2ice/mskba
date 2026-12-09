<?php

namespace App\Modules\Identity\Application\Services;

use App\Modules\Identity\Domain\Models\User;
use Illuminate\Support\Facades\DB;
use LogicException;

/** Preserve IDs, decisions, shared team designs and historical conversations. */
final class UserAnonymizationPrivateData
{
    public function scrubLocked(User $user): void
    {
        if (DB::transactionLevel() === 0 || ! $user->trashed() || $user->isAnonymized()) {
            throw new LogicException('Personal data scrub requires a locked deleted user.');
        }

        $id = $user->id;
        $now = now();
        $claims = DB::table('venue_external_rental_claims')->where('requester_user_id', $id)->lockForUpdate()->pluck('id');
        $edges = DB::table('rental_conversation_edges')->whereIn('chain_id',
            DB::table('rental_conversation_chains')->whereIn('external_claim_id', $claims)->select('id'))->pluck('id');
        // External proof threads can contain PII from either party. Preserve the
        // message IDs/timestamps and decisions, not the confidential free text.
        DB::table('rental_conversation_messages')->whereIn('edge_id', $edges)->update(['body' => 'deleted']);
        DB::table('venue_external_rental_claims')->whereIn('id', $claims)->where('status', 'pending')->update(['status' => 'cancelled']);
        DB::table('venue_external_rental_claims')->whereIn('id', $claims)->update([
            'channel' => null, 'comment' => null, 'review_reason' => null, 'planned_event_id' => null, 'updated_at' => $now,
        ]);
        DB::table('venue_external_rental_claim_revisions')->whereIn('claim_id', $claims)->update([
            'channel' => null, 'comment' => null, 'review_reason' => null,
        ]);
        // Preserve the historical booking and renter ID, remove free-form notes.
        DB::table('venue_external_rental_records')->where('renter_user_id', $id)->whereIn('id', DB::table('venue_external_rental_claims')->whereIn('id', $claims)->whereNotNull('external_rental_record_id')->select('external_rental_record_id'))->update([
            'renter_label' => null, 'internal_note' => null, 'updated_at' => $now,
        ]);
        DB::table('audit_logs')->where('auditable_type', \App\Modules\VenueBooking\Domain\Models\VenueExternalRentalClaim::class)
            ->whereIn('auditable_id', $claims)->update(['old_values' => '[]', 'new_values' => '[]', 'metadata' => '[]']);

        $requests = DB::table('profile_change_requests')->where('user_id', $id)->lockForUpdate()->pluck('id');
        DB::table('profile_change_requests')->whereIn('id', $requests)->whereIn('status', ['pending', 'blocked'])
            ->update(['status' => 'cancelled', 'cancelled_at' => $now]);
        DB::table('profile_change_requests')->whereIn('id', $requests)->update([
            'original_data' => '{}', 'proposed_data' => '{}', 'reason' => 'deleted',
            'review_reason' => null, 'updated_at' => $now,
        ]);
        DB::table('profile_change_request_events')->whereIn('profile_change_request_id', $requests)
            ->update(['reason' => null]);

        // Personal designs are distinct from team-owned shared designs.
        DB::table('uniform_designs')->where('user_id', $id)->whereNull('team_id')->update([
            'name' => 'deleted', 'sizes' => '[]', 'jersey_number' => 1, 'number_enabled' => false, 'logo_source' => 'none', 'logo_team_id' => null,
            'primary_color' => '#111924', 'secondary_color' => '#f58220',
            'deleted_at' => $now, 'updated_at' => $now,
        ]);

        $notifications = DB::table('user_notifications')->where('user_id', $id)->lockForUpdate()->pluck('id');
        DB::table('user_notification_deliveries')->whereIn('user_notification_id', $notifications)->update([
            'recipient' => null, 'external_message_id' => null, 'last_error' => null, 'updated_at' => $now,
        ]);
        DB::table('user_notification_deliveries')->whereIn('user_notification_id', $notifications)
            ->whereIn('status', ['pending', 'failed'])->update(['status' => 'skipped']);
        DB::table('user_notifications')->whereIn('id', $notifications)->update([
            'title' => 'deleted', 'body' => 'deleted', 'action_url' => null, 'action_text' => null,
            'payload' => null, 'status' => 'read', 'updated_at' => $now,
        ]);
        DB::table('audit_logs')->whereIn('auditable_type', [
            \App\Modules\Notification\Domain\Models\UserNotification::class,
            'user_notification',
        ])->whereIn('auditable_id', $notifications)
            ->update(['old_values' => '[]', 'new_values' => '[]', 'metadata' => '[]']);
        DB::table('cookie_consent_events')->where('user_id', $id)->update([
            'user_id' => null, 'ip_address' => null, 'user_agent' => null,
        ]);
    }
}
