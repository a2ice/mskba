<?php

namespace Tests\Feature\Backoffice;

use App\Modules\Identity\Application\Services\StaffSpecializationManager;
use App\Modules\Identity\Domain\Enums\UserOperationalPermissionEnum as Permission;
use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Enums\UserSystemRoleEnum as Role;
use App\Modules\Identity\Domain\Models\ManagerSpecialization;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Identity\Domain\Models\UserOperationalPermission;
use App\Modules\Venue\Application\Services\VenueConfigurationArchive;
use App\Modules\Venue\Domain\Enums\VenueTypeEnum;
use App\Modules\Venue\Domain\Models\Amenity;
use App\Modules\Venue\Domain\Models\Venue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;
use ZipArchive;

final class VenueConfigurationArchiveTest extends TestCase
{
    use RefreshDatabase;

    private function actor(Role $role): User
    {
        return User::factory()->create(['status'=>UserStatusEnum::CONFIRMED,'system_role'=>$role]);
    }

    private function image(): string
    {
        $im=imagecreatetruecolor(3,3);
        ob_start();imagepng($im);$bytes=ob_get_clean();imagedestroy($im);
        return $bytes;
    }

    public function test_roundtrip_remaps_passages_preserves_rental_data_and_does_not_duplicate_photos(): void
    {
        Storage::fake('public');Storage::fake('local');
        $super=$this->actor(Role::SUPERADMIN);
        $venue=Venue::factory()->create(['type'=>VenueTypeEnum::SPORTS_HALL,'name'=>'Тестовая площадка','short_description'=>'Исходное описание']);
        $court=$venue->primaryCourt()->firstOrFail();
        $neighbor=$venue->courts()->create(['name'=>'Зал 2','alias'=>'zal-2','environment'=>'indoor','sort_order'=>20,'is_primary'=>false,'hoops_count'=>2]);
        $court->update(['hoops_count'=>2,'length_meters'=>28,'width_meters'=>15,'ceiling_height_meters'=>7.5,'visual_settings'=>[
            'seat_type'=>'chair','side_hoops'=>['long_1'=>['count'=>2,'positions'=>[25,75]]],
            'passages'=>[['type'=>'passage','wall'=>'long_1','width_meters'=>1.2,'height_meters'=>2.1,'position_percent'=>50,'target_court_id'=>$neighbor->id,'has_door'=>true]],
        ]]);
        $amenity=Amenity::factory()->create(['alias'=>'transfer-test-court','scope'=>'court','applies_to'=>'all','is_active'=>true]);
        $court->amenities()->attach($amenity);
        $bytes=$this->image();
        Storage::disk('public')->put('source.png',$bytes);
        $court->media()->create(['collection'=>'gallery','source'=>'upload','disk'=>'public','path'=>'source.png','mime'=>'image/png','size'=>strlen($bytes),'is_featured'=>true,'sort_order'=>0]);
        $service=app(VenueConfigurationArchive::class);
        $archive=$service->export($super,$venue->fresh());
        try {
            $zip=new ZipArchive;$this->assertTrue($zip->open($archive));$manifest=json_decode($zip->getFromName('manifest.json'),true);$zip->close();
            $passage=$manifest['courts'][0]['fields']['visual_settings']['passages'][0];
            $this->assertSame('zal-2',$passage['target_court_alias']);
            $this->assertArrayNotHasKey('target_court_id',$passage);
            $this->assertArrayNotHasKey('rental_enabled',$manifest['courts'][0]['fields']);

            // Same aliases, different IDs, as on a second environment.
            $neighbor->update(['alias'=>'old-zal-2']);
            $newNeighbor=$venue->courts()->create(['name'=>'Старое название','alias'=>'zal-2','environment'=>'indoor','sort_order'=>30,'is_primary'=>false,'hoops_count'=>2,'rental_enabled'=>true]);
            $court->update(['visual_settings'=>null,'length_meters'=>20,'rental_enabled'=>false,'whole_price_per_step_minor'=>77700]);
            $court->amenities()->detach();
            $court->media()->delete();
            $venue->update(['short_description'=>'Старое описание','requires_booking'=>true]);
            $result=$service->import($super,$venue->fresh(),$archive);
            $this->assertSame(2,$result['courts']);
            $this->assertSame(1,$result['images']);
            $court->refresh();$venue->refresh();$newNeighbor->refresh();
            $this->assertSame($newNeighbor->id,$court->visual_settings['passages'][0]['target_court_id']);
            $this->assertSame('chair',$court->visual_settings['seat_type']);
            $this->assertSame('28.00',$court->length_meters);
            $this->assertSame('Исходное описание',$venue->short_description);
            $this->assertTrue($venue->requires_booking);
            $this->assertFalse($court->rental_enabled);
            $this->assertSame(77700,$court->whole_price_per_step_minor);
            $this->assertTrue($newNeighbor->rental_enabled);
            $this->assertSame(3,$venue->courts()->count());
            $this->assertTrue($court->amenities()->whereKey($amenity->id)->exists());
            $media=$court->media()->firstOrFail();
            $this->assertSame($bytes,Storage::disk('public')->get($media->path));
            $this->assertSame(0,$service->import($super,$venue->fresh(),$archive)['images']);
            $this->assertSame($media->id,$court->media()->firstOrFail()->id);
        } finally {@unlink($archive);}
    }

    public function test_invalid_archive_cannot_change_existing_records_and_edit_permission_is_required(): void
    {
        $super=$this->actor(Role::SUPERADMIN);
        $manager=$this->actor(Role::MANAGER);
        app(StaffSpecializationManager::class)->sync($super,$manager,[ManagerSpecialization::where('code','venue_admin')->firstOrFail()->id]);
        $venue=Venue::factory()->create(['type'=>VenueTypeEnum::SPORTS_HALL]);
        $court=$venue->primaryCourt()->firstOrFail();
        $service=app(VenueConfigurationArchive::class);
        $this->assertTrue($service->canTransfer($manager,$venue));
        $archive=$service->export($manager,$venue,$court);
        try {
            $zip=new ZipArchive;$this->assertTrue($zip->open($archive));$manifest=json_decode($zip->getFromName('manifest.json'),true);
            $manifest['courts'][0]['fields']['rental_enabled']=true;
            $zip->addFromString('manifest.json',json_encode($manifest));$zip->close();
            try {$service->import($manager,$venue,$archive,$court);$this->fail('Unexpected import');}
            catch (ValidationException) {}
            $this->assertSame($court->getRawOriginal('rental_enabled'),$court->fresh()->getRawOriginal('rental_enabled'));
            UserOperationalPermission::query()->create(['user_id'=>$manager->id,'permission'=>Permission::EDIT_VENUES,'is_allowed'=>false]);
            $this->assertFalse($service->canTransfer($manager,$venue));
            try {$service->export($manager,$venue,$court);$this->fail('Unexpected export');}
            catch (HttpException $e) {$this->assertSame(403,$e->getStatusCode());}
            try {$service->import($manager,$venue,$archive,$court);$this->fail('Unexpected import');}
            catch (HttpException $e) {$this->assertSame(403,$e->getStatusCode());}
        } finally {@unlink($archive);}
    }
}
