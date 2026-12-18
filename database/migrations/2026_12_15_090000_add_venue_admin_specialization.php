<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Filament entry is an independent permission.
        DB::table('manager_specializations')->insertOrIgnore([
            'code' => 'venue_admin',
            'name' => 'Админ площадок',
            'permissions' => json_encode([
                'venue.create',
                'venue.edit',
                'venue.edit.banner',
                'backoffice.venue.manage',
                'backoffice.venue.moderate',
                'backoffice.venue.bookings.view',
                'backoffice.venue.bookings.manage',
                'backoffice.venue.integrations.view',
                'backoffice.venue.integrations.manage',
                'backoffice.venue.integrations.execute',
                'backoffice.venue.integrations.audit',
            ], JSON_THROW_ON_ERROR),
            'is_system' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        // Profiles and assignments are editable operational data.
        // Do not silently remove or rewrite them on a code rollback.
    }
};
