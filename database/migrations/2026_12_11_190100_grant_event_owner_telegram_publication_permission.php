<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $ids = DB::table('contract_memberships')
            ->where('scope_type', 'event')->whereIn('access_level', ['owner', 'owner_candidate'])
            ->whereIn('contract_id', DB::table('contracts')->where('status', 'active')->select('id'))
            ->whereIn('contract_id', DB::table('contract_permissions')->where('permission', 'event.update')->select('contract_id'))
            ->pluck('contract_id')->unique();

        foreach ($ids->chunk(500) as $chunk) {
            DB::table('contract_permissions')->insertOrIgnore($chunk->map(fn ($id): array => [
                'contract_id' => $id,
                'permission' => 'event.telegram_publications.manage',
                'created_at' => now(), 'updated_at' => now(),
            ])->values()->all());
        }
    }

    public function down(): void
    {
        // Preserve explicit grants.
    }
};
