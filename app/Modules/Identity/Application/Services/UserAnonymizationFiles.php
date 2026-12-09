<?php

namespace App\Modules\Identity\Application\Services;

use App\Modules\Identity\Domain\Exceptions\UserCannotBeChangedException;
use App\Modules\Identity\Domain\Models\Profile;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Media\Domain\Models\Media;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use LogicException;

/**
 * File deletion is deliberately separate from SQL scrubbing. A durable queue is
 * committed together with the irreversible tombstone; a failed disk operation
 * never restores the user or loses the exact cleanup path.
 */
final class UserAnonymizationFiles
{
    public function prepareLocked(User $user): void
    {
        if (DB::transactionLevel() === 0 || ! $user->trashed() || $user->isAnonymized()) {
            throw new LogicException('Personal file planning requires a locked deleted user.');
        }

        $profileIds = DB::table('profiles')->where('user_id', $user->id)->lockForUpdate()->pluck('id');
        $designIds = DB::table('uniform_designs')->where('user_id', $user->id)
            ->whereNull('team_id')->lockForUpdate()->pluck('id');
        $media = DB::table('media')->where(function ($query) use ($profileIds, $designIds, $user): void {
            $query->where(fn ($q) => $q->whereIn('mediable_type', ['profile', Profile::class])->whereIn('mediable_id', $profileIds))
                ->orWhere(fn ($q) => $q->whereIn('mediable_type', ['user', User::class])->where('mediable_id', $user->id))
                ->orWhere(fn ($q) => $q->whereIn('mediable_type', ['uniform_design', \App\Modules\Uniform\Domain\Models\UniformDesign::class])->whereIn('mediable_id', $designIds));
        })->orderBy('id')->lockForUpdate()->get();
        $mediaIds = $media->pluck('id');

        // A personal media row must never be repurposed as a public library or
        // event attachment. Leave ambiguous historical cases for manual review.
        if (DB::table('site_media_assets')->whereIn('current_media_id', $mediaIds)
            ->orWhereIn('previous_media_id', $mediaIds)->exists()
            || DB::table('event_result_photo_tags')->whereIn('media_id', $mediaIds)->exists()) {
            $this->deny();
        }

        foreach ($media as $item) {
            $ownerIsProfile = in_array($item->mediable_type, ['profile', Profile::class], true);
            $id = (int) $item->mediable_id;
            $prefix = match (true) {
                $ownerIsProfile && $item->collection === 'avatar' && $item->disk === 'public' => "avatars/{$id}/",
                $ownerIsProfile && in_array($item->collection, ['player_character_face_front', 'player_character_face_left', 'player_character_face_right'], true) && $item->disk === 'local' => 'player-character-faces/'.$id.'/'.substr($item->collection, strlen('player_character_face_')).'/',
                $ownerIsProfile && $item->collection === 'banner' && $item->disk === 'public' => "entity-banners/profile/{$id}/",
                ! $ownerIsProfile && $item->collection === 'player_generation_logos' && $item->disk === 'local' => "player-generation-logos/{$id}/",
                in_array($item->mediable_type, ['uniform_design', \App\Modules\Uniform\Domain\Models\UniformDesign::class], true)
                    && $item->collection === 'uniform_design_logo' && $item->disk === 'local' => 'uniform-designs/'.$user->id.'/',
                default => null,
            };
            if ($prefix === null || ! $this->matches($item->path, $prefix, ['webp'])) {
                $this->deny();
            }
            $this->enqueue($user, $item->disk, $item->path, $mediaIds->all());

            if ($item->original_path !== null || $item->original_disk !== null) {
                if (! $ownerIsProfile || $item->collection !== 'banner' || $item->original_disk !== 'local'
                    || ! $this->matches($item->original_path, "entity-banner-originals/profile/{$id}/", ['jpg', 'png', 'webp'])) {
                    $this->deny();
                }
                $this->enqueue($user, $item->original_disk, $item->original_path, $mediaIds->all());
            }
        }

        $this->prepareExternalClaimFiles($user);

        // All file paths have been validated before any personal row is scrubbed.
        foreach ($media as $item) {
            DB::table('media')->where('id', $item->id)->update([
                'disk' => 'local', 'path' => 'deleted/media/'.$item->id,
                'original_disk' => null, 'original_path' => null,
                'title' => null, 'description' => null, 'source_reference' => null,
                'crop_draft' => null, 'crop_applied' => null,
                'mime' => null, 'size' => null, 'width' => null, 'height' => null,
                'is_featured' => false, 'deleted_at' => now(), 'updated_at' => now(),
            ]);
        }
        DB::table('audit_logs')->whereIn('auditable_type', [Media::class, 'media'])
            ->whereIn('auditable_id', $mediaIds)
            ->update(['old_values' => '[]', 'new_values' => '[]', 'metadata' => '[]']);
        $this->scrubRemovedMediaAudits($user, $profileIds->all(), $designIds->all());
    }

    private function prepareExternalClaimFiles(User $user): void
    {
        $claims = DB::table('venue_external_rental_claims')->where('requester_user_id', $user->id)
            ->orderBy('id')->lockForUpdate()->pluck('id');
        $files = DB::table('venue_external_rental_claim_files')->whereIn('claim_id', $claims)->orderBy('id')->lockForUpdate()->get();
        foreach ($files as $file) {
            if (! $this->matches($file->path, 'venue-external-rental-claims/'.$user->id.'/', ['jpg', 'png', 'pdf', 'txt'])
                || DB::table('venue_external_rental_claim_files')->where('path', $file->path)->where('id', '!=', $file->id)->exists()) {
                $this->deny();
            }
            // Remove the reference and enqueue within the same SQL transaction.
            // If another reference exists, rollback leaves both the file and row untouched.
            DB::table('venue_external_rental_claim_files')->where('id', $file->id)->delete();
            $this->enqueue($user, 'local', $file->path, []);
        }
    }

    /** Recover ownership from full historical snapshots, not the audit actor. */
    private function scrubRemovedMediaAudits(User $user, array $profiles, array $designs): void
    {
        $owners = [
            'profile' => $profiles, Profile::class => $profiles,
            'user' => [$user->id], User::class => [$user->id],
            'uniform_design' => $designs, \App\Modules\Uniform\Domain\Models\UniformDesign::class => $designs,
        ];
        $base = DB::table('audit_logs')->whereIn('auditable_type', [Media::class, 'media'])
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('media')->whereColumn('media.id', 'audit_logs.auditable_id'));

        // Use the connection grammar for JSON extraction and cast to text so
        // historical numeric and string IDs are handled on both SQL engines.
        $grammar = DB::connection()->getQueryGrammar();
        $candidates = (clone $base)->where(function ($query) use ($owners, $grammar): void {
            foreach (['old_values', 'new_values'] as $column) {
                foreach ($owners as $type => $ids) {
                    if ($ids === []) {
                        continue;
                    }
                    $query->orWhere(fn ($q) => $q->where($column.'->mediable_type', $type)
                        ->whereIn(DB::raw('CAST('.$grammar->wrap($column.'->mediable_id').' AS TEXT)'), array_map('strval', $ids)));
                }
            }
        })->select('auditable_id')->distinct()->orderBy('auditable_id');

        $candidates->chunkById(100, function ($rows) use ($base, $owners): void {
            foreach ($rows as $row) {
                $logs = (clone $base)->where('auditable_id', $row->auditable_id)->lockForUpdate()->get();
                $verified = false;
                foreach ($logs as $log) {
                    foreach ([$log->old_values, $log->new_values] as $json) {
                        $snapshot = json_decode((string) $json, true);
                        if (! is_array($snapshot)) {
                            continue;
                        }
                        if (! array_key_exists('mediable_type', $snapshot) && ! array_key_exists('mediable_id', $snapshot)) {
                            continue;
                        }
                        // A reassigned/shared or partially specified owner needs
                        // review; do not erase another entity's audit evidence.
                        if (! isset($snapshot['mediable_type'], $snapshot['mediable_id'])
                            || ! in_array((string) $snapshot['mediable_id'],
                                array_map('strval', $owners[$snapshot['mediable_type']] ?? []), true)) {
                            $this->deny();
                        }
                        $verified = true;
                    }
                }
                if ($verified) {
                    DB::table('audit_logs')->whereIn('id', $logs->pluck('id'))
                        ->update(['old_values' => '[]', 'new_values' => '[]', 'metadata' => '[]']);
                }
            }
        }, 'auditable_id');
    }

    /** Preserve generation IDs for financial ledger references. */
    public function scrubGenerationsLocked(User $user): void
    {
        $rows = DB::table('player_character_generations')->where('user_id', $user->id)
            ->orderBy('id')->lockForUpdate()->get();
        foreach ($rows as $row) {
            if (! in_array($row->status, ['completed', 'failed'], true)) {
                throw new UserCannotBeChangedException('Сначала завершите расчёты по текущей AI-генерации.', 409);
            }
            if ($row->status === 'failed') {
                $charge = DB::table('wallet_operations')->where('idempotency_key', 'pcg:'.$row->public_id.':charge')->first();
                if ($charge !== null) {
                    $entries = DB::table('wallet_ledger_entries')->where('operation_id', $charge->id)->get();
                    foreach ($entries as $entry) {
                        if ($entry->amount_minor >= 0) {
                            continue;
                        }
                        $refund = DB::table('wallet_operations')
                            ->where('idempotency_key', 'pcg:'.$row->public_id.':refund:'.$entry->balance_type)->first();
                        if ($refund === null || (int) DB::table('wallet_ledger_entries')
                            ->where('operation_id', $refund->id)->where('wallet_id', $entry->wallet_id)
                            ->where('balance_type', $entry->balance_type)->sum('amount_minor') !== -(int) $entry->amount_minor) {
                            throw new UserCannotBeChangedException('Сначала завершите возврат оплаты за AI-генерацию.', 409);
                        }
                    }
                }
            }
            if ($row->result_path !== null || $row->result_disk !== null) {
                $prefix = 'player-character-generations/'.$user->id.'/';
                if ($row->result_disk !== 'local' || ! $this->matches($row->result_path, $prefix, ['png'])
                    || $row->result_path !== $prefix.$row->public_id.'.png') {
                    $this->deny();
                }
                // Remove the generation's own reference before checking for others.
                DB::table('player_character_generations')->where('id', $row->id)
                    ->update(['result_disk' => null, 'result_path' => null]);
                $this->enqueue($user, 'local', $row->result_path, []);
            }
            DB::table('player_character_generations')->where('id', $row->id)->update([
                'reference_media_ids' => '[]', 'payload_snapshot' => '{}',
                'result_disk' => null, 'result_path' => null, 'result_mime' => null, 'result_size' => null,
                'provider_run_id' => null, 'error_message' => null, 'error_code' => 'account_anonymized',
                'expires_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    private function matches(?string $path, string $prefix, array $extensions): bool
    {
        if ($path === null || ! str_starts_with($path, $prefix)) {
            return false;
        }
        return preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\.('.implode('|', $extensions).')\z/D', substr($path, strlen($prefix))) === 1;
    }

    private function enqueue(User $user, string $disk, string $path, array $ownMediaIds): void
    {
        if ($this->referenced($disk, $path, $ownMediaIds)) {
            $this->deny();
        }
        DB::table('user_anonymization_file_cleanup')->insertOrIgnore([
            'user_id' => $user->id, 'disk' => $disk, 'path' => $path,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        if (! DB::table('user_anonymization_file_cleanup')->where('disk', $disk)->where('path', $path)
            ->where('user_id', $user->id)->exists()) {
            $this->deny();
        }
    }

    private function referenced(string $disk, string $path, array $ownMediaIds = []): bool
    {
        return DB::table('media')->whereNotIn('id', $ownMediaIds)
            ->where(fn ($q) => $q->where(fn ($q) => $q->where('disk', $disk)->where('path', $path))
                ->orWhere(fn ($q) => $q->where('original_disk', $disk)->where('original_path', $path)))->exists()
            || DB::table('player_character_generations')->where('result_disk', $disk)->where('result_path', $path)->exists()
            || DB::table('site_media_assets')->where('legacy_path', $path)->exists()
            || ($disk === 'local' && DB::table('venue_external_rental_claim_files')->where('path', $path)->exists());
    }

    /** Retry only a committed cleanup entry belonging to an irreversible tombstone. */
    public function clean(int $entryId): bool
    {
        $entry = DB::table('user_anonymization_file_cleanup')->where('id', $entryId)->first();
        if ($entry === null) {
            return true;
        }

        return DB::transaction(function () use ($entryId, $entry): bool {
            $user = User::withTrashed()->whereKey($entry->user_id)->lockForUpdate()->first();
            $locked = DB::table('user_anonymization_file_cleanup')->where('id', $entryId)->lockForUpdate()->first();
            if ($locked === null) {
                return true;
            }
            if (! $user?->isAnonymized() || ! $user->trashed()
                || ! in_array($locked->disk, ['public', 'local'], true)
                || ! $this->validQueuedPath($user, $locked->disk, $locked->path)
                || $this->referenced($locked->disk, $locked->path)) {
                return false;
            }
            $storage = Storage::disk($locked->disk);
            // Deleting an already absent file is an idempotent success.
            if ($storage->exists($locked->path)
                && (! $storage->delete($locked->path) || $storage->exists($locked->path))) {
                return false;
            }
            DB::table('user_anonymization_file_cleanup')->where('id', $entryId)->delete();

            return true;
        }, 3);
    }

    /** @return array{completed: int, pending: int} */
    public function drain(int $limit = 100): array
    {
        $completed = 0;
        $pending = 0;
        $ids = DB::table('user_anonymization_file_cleanup')
            ->orderBy('updated_at')->orderBy('id')->limit(max(1, min(500, $limit)))->pluck('id');

        foreach ($ids as $id) {
            try {
                if ($this->clean((int) $id)) {
                    $completed++;
                    continue;
                }
            } catch (\League\Flysystem\FilesystemException) {
                // Storage exceptions may contain a private path. Do not copy
                // them to application logs or discard the durable retry entry.
            }
            $pending++;
            // Rotate blocked entries so one inaccessible file cannot starve the queue.
            DB::table('user_anonymization_file_cleanup')->where('id', $id)
                ->update(['updated_at' => now()]);
        }

        return ['completed' => $completed, 'pending' => $pending];
    }

    private function validQueuedPath(User $user, string $disk, string $path): bool
    {
        if ($disk === 'local' && ($this->matches($path, 'venue-external-rental-claims/'.$user->id.'/', ['jpg', 'png', 'pdf', 'txt'])
            || $this->matches($path, 'player-generation-logos/'.$user->id.'/', ['webp'])
            || $this->matches($path, 'player-character-generations/'.$user->id.'/', ['png'])
            || $this->matches($path, 'uniform-designs/'.$user->id.'/', ['webp']))) {
            return true;
        }
        foreach (DB::table('profiles')->where('user_id', $user->id)->pluck('id') as $id) {
            if ($disk === 'public' && ($this->matches($path, "avatars/{$id}/", ['webp'])
                || $this->matches($path, "entity-banners/profile/{$id}/", ['webp']))) {
                return true;
            }
            if ($disk === 'local' && $this->matches($path, "entity-banner-originals/profile/{$id}/", ['jpg', 'png', 'webp'])) {
                return true;
            }
            foreach (['front', 'left', 'right'] as $slot) {
                if ($disk === 'local' && $this->matches($path, "player-character-faces/{$id}/{$slot}/", ['webp'])) {
                    return true;
                }
            }
        }
        return false;
    }

    private function deny(): never
    {
        throw new UserCannotBeChangedException('Окончательное удаление недоступно: требуется проверка принадлежности личных медиа.', 409);
    }
}
