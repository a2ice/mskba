<?php

namespace Tests\Feature\Identity;

use App\Modules\Identity\Domain\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class IdentityReferenceIntegrityTest extends TestCase
{
    use RefreshDatabase;

    public function test_contact_reference_requires_existing_identity_after_physical_deletion(): void
    {
        $owner = User::factory()->create(['username' => 'reference_fixture']);
        $ownerId = $owner->id;
        DB::table('users')->where('id', $owner->id)->delete();

        $this->expectException(QueryException::class);
        DB::table('contacts')->insert([
            'contactable_type' => 'user',
            'contactable_id' => $ownerId,
            'type' => 'email',
            'value' => 'reference-fixture@example.org',
        ]);
    }

    public function test_existing_soft_deleted_identity_can_keep_historical_contact(): void
    {
        $owner = User::factory()->create(['username' => 'history_fixture']);
        $owner->delete();

        $contactId = DB::table('contacts')->insertGetId([
            'contactable_type' => 'user',
            'contactable_id' => $owner->id,
            'type' => 'email',
            'value' => 'history-fixture@example.org',
        ]);
        $this->assertDatabaseHas('contacts', [
            'id' => $contactId,
            'contactable_id' => $owner->id,
        ]);
    }
}
