<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $ids = DB::table('contract_memberships')
            ->where('scope_type', 'venue')
            ->whereIn('access_level', ['owner', 'primary_manager'])
            ->whereIn('contract_id', DB::table('contracts')->where('status', 'active')
                ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
                ->select('id'))
            ->whereIn('contract_id', DB::table('contract_permissions')->where('permission', 'edit')->select('contract_id'))
            ->pluck('contract_id')->unique();

        foreach ($ids->chunk(500) as $chunk) {
            $now = now();
            DB::table('contract_permissions')->insertOrIgnore($chunk->map(fn ($id): array => [
                'contract_id' => $id,
                'permission' => 'edit.banner',
                'created_at' => $now,
                'updated_at' => $now,
            ])->values()->all());
        }
    }

    public function down(): void
    {
        // Preserve explicit grants if the code is rolled back.
    }
};
