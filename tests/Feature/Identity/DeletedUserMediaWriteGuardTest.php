<?php

namespace Tests\Feature\Identity;

use App\Modules\Identity\Application\UseCases\ActivateProfileAvatarHandler;
use App\Modules\Identity\Application\UseCases\PersistValidatedPlayerCharacterFaceReferencesHandler;
use App\Modules\Identity\Application\UseCases\StoreProfileAvatarHandler;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Media\Application\Services\EntityBannerManager;
use App\Modules\Media\Application\Services\WebpImageNormalizer;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class DeletedUserMediaWriteGuardTest extends TestCase
{
    use RefreshDatabase;

    public function test_stale_profile_cannot_write_or_activate_media_after_deletion(): void
    {
        Storage::fake('public');
        Storage::fake('local');
        $user = User::factory()->create();
        $profile = $user->createProfile([]);
        $image = UploadedFile::fake()->image('portrait.jpg', 1200, 900)->get();
        $avatar = app(StoreProfileAvatarHandler::class)->handle($profile, $image);
        $reference = app(WebpImageNormalizer::class)->normalize($image, 512);
        $user->delete();

        foreach ([
            fn () => app(StoreProfileAvatarHandler::class)->handle($profile, $image),
            fn () => app(PersistValidatedPlayerCharacterFaceReferencesHandler::class)
                ->handle($profile, ['front' => $reference]),
            fn () => app(EntityBannerManager::class)->replace($profile, $image, [
                'x' => 0, 'y' => 0.15, 'width' => 1, 'height' => 0.444444,
            ]),
            fn () => app(ActivateProfileAvatarHandler::class)->handle($profile, $avatar->id),
            fn () => app(\App\Modules\Identity\Application\UseCases\DeleteProfileAvatarHandler::class)->handle($profile, $avatar->id),
            fn () => app(EntityBannerManager::class)->remove($profile),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('A stale request wrote media for a deleted user.');
            } catch (ModelNotFoundException) {
                $this->assertSame([$avatar->path], Storage::disk('public')->allFiles());
                $this->assertSame([], Storage::disk('local')->allFiles());
                $this->assertSame(1, $profile->media()->count());
            }
        }
    }
}
