<?php

namespace Tests\Feature\Ai;

use App\Modules\Identity\Domain\Models\User;
use App\Modules\Media\Domain\Models\Media;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class PlayerGenerationLogoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    public function test_logos_are_private_normalized_webp_and_limited_to_three(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $index = route('account.player-character.logos.index');

        $this->actingAs($owner)->getJson($index)->assertOk()->assertJsonCount(0, 'logos');

        $created = [];
        for ($i = 1; $i <= 3; $i++) {
            $response = $this->actingAs($owner)->post($index, [
                'logo' => UploadedFile::fake()->image("club-{$i}.png", 1200, 700),
            ], ['Accept' => 'application/json']);
            $response->assertCreated();
            $created[] = (int) $response->json('logo.id');
        }

        $this->actingAs($owner)->getJson($index)->assertJsonCount(3, 'logos');
        $media = Media::query()->findOrFail($created[0]);
        $this->assertSame('image/webp', $media->mime);
        $this->assertLessThanOrEqual(500, max($media->width, $media->height));
        $this->assertSame('local', $media->disk);
        Storage::disk('local')->assertExists($media->path);

        $this->actingAs($other)->get(route('account.player-character.logos.show', $media))->assertNotFound();
        $this->actingAs($other)->deleteJson(route('account.player-character.logos.destroy', $media))->assertNotFound();
        $this->actingAs($owner)->get(route('account.player-character.logos.show', $media))
            ->assertOk()->assertHeader('Content-Type', 'image/webp');

        $this->actingAs($owner)->post($index, [
            'logo' => UploadedFile::fake()->image('fourth.png', 1200, 700),
        ], ['Accept' => 'application/json'])->assertStatus(422);
        $this->assertSame(3, Media::query()->where('collection', 'player_generation_logos')->count());

        $this->actingAs($owner)->deleteJson(route('account.player-character.logos.destroy', $media))->assertOk();
        Storage::disk('local')->assertMissing($media->path);
        $this->actingAs($owner)->getJson($index)->assertJsonCount(2, 'logos');
    }

    public function test_stale_logo_removal_cannot_recreate_private_audit_after_anonymization(): void
    {
        config(['audit.enabled' => true, 'audit.ignore_console' => false]);
        $owner = User::factory()->create(['username' => 'stale_logo_owner']);
        $admin = User::factory()->create([
            'system_role' => 'superadmin', 'status' => 'confirmed', 'password' => 'password',
        ]);
        $path = 'player-generation-logos/'.$owner->id.'/'.\Illuminate\Support\Str::uuid().'.webp';
        Storage::disk('local')->put($path, 'synthetic image');
        $media = Media::query()->create([
            'mediable_type' => User::class, 'mediable_id' => $owner->id,
            'collection' => 'player_generation_logos', 'disk' => 'local', 'path' => $path,
            'title' => 'private historical filename',
        ]);
        $request = \Illuminate\Http\Request::create('/fixture', 'DELETE');
        $request->setUserResolver(fn () => $owner);
        $owner->delete();
        app(\App\Modules\Identity\Application\UseCases\AdminForceDeleteUserHandler::class)->handle(
            $admin, $owner->id, $owner->username, 'password', 'Synthetic fixture anonymization.',
        );
        try {
            app(\App\Modules\Identity\Presentation\Http\Controllers\PlayerGenerationLogoController::class)->destroy($request, $media);
            $this->fail('Stale removal accepted.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(404, $e->getStatusCode());
        }
        Storage::disk('local')->assertExists($path);
        $this->assertDatabaseHas('media', ['id' => $media->id, 'path' => 'deleted/media/'.$media->id, 'title' => null]);
        foreach (\Illuminate\Support\Facades\DB::table('audit_logs')->where('auditable_type', Media::class)->where('auditable_id', $media->id)->get() as $audit) {
            $this->assertSame([], json_decode($audit->old_values, true));
            $this->assertSame([], json_decode($audit->new_values, true));
        }
    }

}
