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

}
