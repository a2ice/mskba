<?php

namespace Tests\Feature\Identity;

use App\Modules\Identity\Application\Services\UserAnonymizationFiles;
use App\Modules\Identity\Application\UseCases\AdminForceDeleteUserHandler;
use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Enums\UserSystemRoleEnum;
use App\Modules\Identity\Domain\Exceptions\UserCannotBeChangedException;
use App\Modules\Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

final class UserAnonymizationFilesTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        Storage::fake('public');
        Storage::fake('local');
        $actor = User::factory()->create([
            'system_role' => UserSystemRoleEnum::SUPERADMIN,
            'status' => UserStatusEnum::CONFIRMED,
            'password' => 'password',
        ]);
        $user = User::factory()->create(['username' => 'file_fixture_'.Str::random(8)]);
        $profile = $user->createProfile([]);
        return [$actor, $user, $profile];
    }

    private function anonymize(User $actor, User $user): void
    {
        app(AdminForceDeleteUserHandler::class)->handle(
            $actor, $user->id, $user->username, 'password', 'Synthetic fixture anonymization.',
        );
    }

    public function test_private_media_are_scrubbed_and_cleanup_is_idempotent(): void
    {
        [$actor, $user, $profile] = $this->fixture();
        $avatar = 'avatars/'.$profile->id.'/'.Str::uuid().'.webp';
        $face = 'player-character-faces/'.$profile->id.'/front/'.Str::uuid().'.webp';
        $banner = 'entity-banners/profile/'.$profile->id.'/'.Str::uuid().'.webp';
        $original = 'entity-banner-originals/profile/'.$profile->id.'/'.Str::uuid().'.jpg';
        $other = User::factory()->create()->createProfile([]);
        $foreign = 'avatars/'.$other->id.'/'.Str::uuid().'.webp';
        foreach ([['public',$avatar],['local',$face],['public',$banner],['local',$original],['public',$foreign]] as [$disk,$path]) {
            Storage::disk($disk)->put($path, 'synthetic fixture');
        }

        $avatarRow = $profile->media()->create(['collection'=>'avatar','disk'=>'public','path'=>$avatar,'title'=>'fixture']);
        $profile->media()->create(['collection'=>'player_character_face_front','disk'=>'local','path'=>$face]);
        $profile->media()->create(['collection'=>'banner','disk'=>'public','path'=>$banner,'original_disk'=>'local','original_path'=>$original]);
        $other->media()->create(['collection'=>'avatar','disk'=>'public','path'=>$foreign]);
        $user->delete();
        $this->anonymize($actor, $user);

        $this->assertTrue(User::withTrashed()->findOrFail($user->id)->isAnonymized());
        $this->assertDatabaseCount('user_anonymization_file_cleanup', 4);
        $this->assertDatabaseHas('media',['id'=>$avatarRow->id,'path'=>'deleted/media/'.$avatarRow->id,'title'=>null]);
        $this->assertSame(0,$profile->media()->count());
        Storage::disk('public')->assertExists($avatar);
        foreach (DB::table('user_anonymization_file_cleanup')->pluck('id') as $id) {
            $this->assertTrue(app(UserAnonymizationFiles::class)->clean($id));
            $this->assertTrue(app(UserAnonymizationFiles::class)->clean($id));
        }
        Storage::disk('public')->assertMissing([$avatar,$banner]);
        Storage::disk('local')->assertMissing([$face,$original]);
        Storage::disk('public')->assertExists($foreign);
        $this->assertDatabaseCount('user_anonymization_file_cleanup',0);
    }

    public function test_shared_media_blocks_anonymization_atomically(): void
    {
        [$actor,$user,$profile] = $this->fixture();
        $path = 'avatars/'.$profile->id.'/'.Str::uuid().'.webp';
        Storage::disk('public')->put($path,'synthetic fixture');
        $profile->media()->create(['collection'=>'avatar','disk'=>'public','path'=>$path]);
        User::factory()->create()->createProfile([])->media()
            ->create(['collection'=>'avatar','disk'=>'public','path'=>$path]);
        $user->delete();
        try {
            $this->anonymize($actor,$user);
            $this->fail('Shared path was accepted.');
        } catch (UserCannotBeChangedException) {
            $this->assertFalse(User::withTrashed()->findOrFail($user->id)->isAnonymized());
        }
        $this->assertDatabaseCount('user_anonymization_file_cleanup',0);
        $this->assertDatabaseCount('media',2);
        Storage::disk('public')->assertExists($path);
    }

    public function test_cleanup_refuses_new_reference_and_can_be_retried(): void
    {
        [$actor,$user,$profile] = $this->fixture();
        $path = 'avatars/'.$profile->id.'/'.Str::uuid().'.webp';
        Storage::disk('public')->put($path,'synthetic fixture');
        $profile->media()->create(['collection'=>'avatar','disk'=>'public','path'=>$path]);
        $user->delete();
        $this->anonymize($actor,$user);
        $entry = DB::table('user_anonymization_file_cleanup')->sole();
        $other = User::factory()->create()->createProfile([])->media()
            ->create(['collection'=>'avatar','disk'=>'public','path'=>$path]);
        $this->assertFalse(app(UserAnonymizationFiles::class)->clean($entry->id));
        Storage::disk('public')->assertExists($path);
        $this->assertDatabaseHas('user_anonymization_file_cleanup',['id'=>$entry->id]);
        $other->forceFill(['path'=>'fixture/other.webp'])->save();
        $this->assertTrue(app(UserAnonymizationFiles::class)->clean($entry->id));
        Storage::disk('public')->assertMissing($path);
        $this->assertTrue(User::withTrashed()->findOrFail($user->id)->isAnonymized());
    }

    public function test_failed_storage_operation_keeps_durable_entry_for_retry(): void
    {
        [$actor, $user, $profile] = $this->fixture();
        $path = 'avatars/'.$profile->id.'/'.Str::uuid().'.webp';
        $disk = Storage::disk('public');
        $disk->put($path, 'synthetic fixture');
        $profile->media()->create(['collection' => 'avatar', 'disk' => 'public', 'path' => $path]);
        $user->delete();
        $this->anonymize($actor, $user);
        $manager = Storage::getFacadeRoot();
        $unavailable = \Mockery::mock(\Illuminate\Filesystem\FilesystemAdapter::class);
        $unavailable->shouldReceive('exists')->with($path)->once()->andReturnTrue();
        $unavailable->shouldReceive('delete')->with($path)->once()->andReturnFalse();
        Storage::shouldReceive('disk')->with('public')->once()->andReturn($unavailable);
        try {
            $this->artisan('identity:clean-anonymized-files')
                ->expectsOutput('Completed: 0; pending retry: 1')->assertExitCode(1);
        } finally {
            Storage::swap($manager);
        }
        $this->assertDatabaseCount('user_anonymization_file_cleanup', 1);
        $disk->assertExists($path);
        $this->assertTrue(User::withTrashed()->findOrFail($user->id)->isAnonymized());
        $this->artisan('identity:clean-anonymized-files')
            ->expectsOutput('Completed: 1; pending retry: 0')->assertExitCode(0);
        $disk->assertMissing($path);
        $this->assertDatabaseCount('user_anonymization_file_cleanup', 0);
    }


    public function test_terminal_generation_and_profile_request_are_scrubbed_without_losing_ids(): void
    {
        [$actor, $user, $profile] = $this->fixture();
        $publicId = (string) Str::uuid();
        $path = 'player-character-generations/'.$user->id.'/'.$publicId.'.png';
        Storage::disk('local')->put($path, 'synthetic image');
        $generation = DB::table('player_character_generations')->insertGetId([
            'public_id' => $publicId, 'user_id' => $user->id, 'provider' => 'github_openai',
            'status' => 'completed', 'reference_media_ids' => '[1]', 'payload_snapshot' => '{"fixture":"private"}',
            'result_disk' => 'local', 'result_path' => $path, 'result_mime' => 'image/png',
            'provider_run_id' => 'fixture', 'completed_at' => now(),
        ]);
        $request = DB::table('profile_change_requests')->insertGetId([
            'user_id' => $user->id, 'status' => 'pending', 'original_data' => '{"first_name":"Original"}',
            'proposed_data' => '{"first_name":"Proposed"}', 'reason' => 'Private fixture',
        ]);
        $design = DB::table('uniform_designs')->insertGetId([
            'user_id' => $user->id, 'name' => 'Personal fixture', 'sizes' => '[]', 'logo_source' => 'custom',
        ]);
        $logo = 'uniform-designs/'.$user->id.'/'.Str::uuid().'.webp';
        Storage::disk('local')->put($logo, 'synthetic logo');
        DB::table('media')->insert([
            'mediable_type' => 'uniform_design', 'mediable_id' => $design,
            'collection' => 'uniform_design_logo', 'disk' => 'local', 'path' => $logo,
        ]);
        $user->delete();
        $this->anonymize($actor, $user);
        $this->assertDatabaseHas('player_character_generations', [
            'id' => $generation, 'public_id' => $publicId, 'user_id' => $user->id,
            'status' => 'completed', 'result_path' => null, 'provider_run_id' => null,
            'error_code' => 'account_anonymized',
        ]);
        $this->assertSame('{}', DB::table('player_character_generations')->where('id', $generation)->value('payload_snapshot'));
        $this->assertDatabaseHas('profile_change_requests', ['id' => $request, 'status' => 'cancelled', 'reason' => 'deleted']);
        $this->assertDatabaseHas('uniform_designs', ['id' => $design, 'name' => 'deleted', 'logo_source' => 'none']);
        $this->assertDatabaseCount('user_anonymization_file_cleanup', 2);
        $this->assertSame(['completed' => 2, 'pending' => 0], app(UserAnonymizationFiles::class)->drain());
        Storage::disk('local')->assertMissing([$path, $logo]);
    }

    public function test_active_generation_blocks_final_anonymization(): void
    {
        [$actor, $user, $profile] = $this->fixture();
        DB::table('player_character_generations')->insert([
            'public_id' => (string) Str::uuid(), 'user_id' => $user->id, 'provider' => 'github_openai',
            'status' => 'processing', 'reference_media_ids' => '[]', 'payload_snapshot' => '{}',
        ]);
        $user->delete();
        try {
            $this->anonymize($actor, $user);
            $this->fail('An unresolved generation was anonymized.');
        } catch (UserCannotBeChangedException) {
            $this->assertFalse(User::withTrashed()->findOrFail($user->id)->isAnonymized());
        }
        $this->assertDatabaseCount('user_anonymization_file_cleanup', 0);
    }


    public function test_late_notification_write_cannot_repopulate_personal_data(): void
    {
        [$actor, $user, $profile] = $this->fixture();
        $notification = \App\Modules\Notification\Domain\Models\UserNotification::query()->create([
            'user_id' => $user->id, 'type' => 'system', 'status' => 'new',
            'title' => 'Private fixture', 'body' => 'Private fixture', 'payload' => ['private' => 'fixture'],
        ]);
        $delivery = \App\Modules\Notification\Domain\Models\UserNotificationDelivery::query()->create([
            'user_notification_id' => $notification->id, 'channel' => 'email',
            'recipient' => 'fixture@example.test', 'status' => 'pending',
        ]);
        $user->delete();
        $this->anonymize($actor, $user);
        $notification->update(['title' => 'Late fixture', 'body' => 'Late fixture', 'payload' => ['private' => 'late']]);
        $delivery->update(['recipient' => 'late@example.test', 'last_error' => 'Private fixture', 'status' => 'failed']);
        $this->assertDatabaseHas('user_notifications', [
            'id' => $notification->id, 'title' => 'deleted', 'body' => 'deleted', 'payload' => null, 'status' => 'read',
        ]);
        $this->assertDatabaseHas('user_notification_deliveries', [
            'id' => $delivery->id, 'recipient' => null, 'last_error' => null, 'status' => 'skipped',
        ]);
    }

    public function test_legacy_user_contact_is_scrubbed_without_touching_other_owners(): void
    {
        [$actor, $user, $profile] = $this->fixture();
        $contact = DB::table('contacts')->insertGetId([
            'contactable_type' => User::class, 'contactable_id' => $user->id,
            'type' => 'email', 'value' => 'legacy-fixture@example.test', 'verified_at' => now(),
        ]);
        $user->delete();
        $this->anonymize($actor, $user);
        $this->assertDatabaseHas('contacts', [
            'id' => $contact, 'value' => 'deleted_'.$contact, 'verified_at' => null, 'ownership_reserved' => false,
        ]);
        $this->assertTrue(User::withTrashed()->findOrFail($user->id)->isAnonymized());
    }


    public function test_removed_personal_media_audit_is_scrubbed_but_unrelated_audit_retained(): void
    {
        [$actor, $user, $profile] = $this->fixture();
        config(['audit.enabled' => true, 'audit.ignore_console' => false]);
        $media = $profile->media()->create([
            'collection' => 'avatar', 'disk' => 'public',
            'path' => 'avatars/'.$profile->id.'/'.Str::uuid().'.webp',
            'title' => 'private historical filename',
        ]);
        $media->update(['title' => 'private changed filename']);
        $media->forceDelete();
        $otherProfile = User::factory()->create()->createProfile([]);
        $other = $otherProfile->media()->create([
            'collection' => 'avatar', 'disk' => 'public',
            'path' => 'avatars/'.$otherProfile->id.'/'.Str::uuid().'.webp',
            'title' => 'unrelated historical filename',
        ]);
        $other->forceDelete();
        $type = \App\Modules\Media\Domain\Models\Media::class;
        $ownAudit = DB::table('audit_logs')->where('auditable_type', $type)->where('auditable_id', $media->id);
        $otherAudit = DB::table('audit_logs')->where('auditable_type', $type)->where('auditable_id', $other->id);
        $this->assertGreaterThanOrEqual(2, (clone $ownAudit)->count());
        $original = $otherAudit->get()->toArray();
        $this->assertNotEmpty($original);
        $user->delete();
        $this->anonymize($actor, $user);
        foreach ($ownAudit->get() as $audit) {
            $this->assertSame([], json_decode($audit->old_values, true));
            $this->assertSame([], json_decode($audit->new_values, true));
            $this->assertSame([], json_decode($audit->metadata, true));
        }
        $this->assertEquals($original, $otherAudit->get()->toArray());
    }

}
