<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Old dictionary rows have no remaining note associations. Serialize with
        // live note writes on each owner's row, as PersonalNotesStore does.
        $unused = static fn (Builder $query) => $query->selectRaw('1')
            ->from('personal_note_tag as link')
            ->whereColumn('link.user_id', 'personal_tags.user_id')
            ->whereColumn('link.personal_tag_id', 'personal_tags.id');

        DB::table('personal_tags')->select('user_id')->distinct()
            ->whereNotExists($unused)->chunkById(100, function ($owners) use ($unused): void {
                foreach ($owners as $owner) {
                    DB::transaction(function () use ($owner, $unused): void {
                        DB::table('users')->where('id', $owner->user_id)->lockForUpdate()->first();
                        DB::table('personal_tags')->where('user_id', $owner->user_id)
                            ->whereNotExists($unused)->delete();
                    });
                }
            }, 'user_id');
    }

    public function down(): void
    {
        // Deleted orphaned dictionary entries had no note data to restore.
    }
};
