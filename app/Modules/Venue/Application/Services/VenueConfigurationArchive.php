<?php

namespace App\Modules\Venue\Application\Services;

use App\Modules\Identity\Application\Services\UserOperationalPermissionChecker;
use App\Modules\Identity\Domain\Enums\UserOperationalPermissionEnum as Permission;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Venue\Domain\Enums\VenueCourtEnvironmentEnum;
use App\Modules\Venue\Domain\Enums\VenueSurfaceTypeEnum;
use App\Modules\Venue\Domain\Models\Amenity;
use App\Modules\Venue\Domain\Models\Venue;
use App\Modules\Venue\Domain\Models\VenueCourt;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;
use ZipArchive;

/** Editorial snapshot, not a database backup or a booking-policy import. */
final class VenueConfigurationArchive
{
    public const MAX_KB = 12288;
    private const MAX_IMAGE = 10485760;
    private const MAX_EXPANDED = 50331648;
    private const FORMAT = 'mskba.venue-configuration';
    private const VENUE = ['name','short_description','full_description'];
    private const COURT = ['name','short_description','full_description','environment','hoops_count','surface_type','length_meters','width_meters','ceiling_height_meters','marking_condition','visual_settings'];
    private const BANNER = ['banner_display_mode','banner_overlay_opacity','banner_overlay_color'];
    private const COURT_MEDIA = ['gallery','court_banner','court_center_logo'];

    public function canTransfer(?User $user, Venue $venue): bool
    {
        if (!$user || $venue->trashed() || $venue->canonical_venue_id !== null) return false;
        $checker = app(UserOperationalPermissionChecker::class);
        return $checker->allows($user, Permission::BACKOFFICE_ACCESS)
            && $checker->allows($user, Permission::BACKOFFICE_VENUE_MANAGE)
            && $checker->allows($user, Permission::EDIT_VENUES);
    }

    public function canBanner(User $user): bool
    {
        return app(UserOperationalPermissionChecker::class)->allows($user, Permission::EDIT_VENUE_BANNERS);
    }

    private function guard(User $user, Venue $venue, ?VenueCourt $court): void
    {
        abort_unless($this->canTransfer($user,$venue) && (!$court || (!$court->trashed() && (int)$court->venue_id === (int)$venue->id)),403);
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['archive'=>$message]);
    }

    private function fields(Model $model,array $keys): array
    {
        $fields=[];
        foreach ($keys as $key) {
            $value=$model->getAttribute($key);
            $fields[$key]=$value instanceof \BackedEnum ? $value->value : $value;
        }
        return $fields;
    }

    public function export(User $user,Venue $venue,?VenueCourt $court=null): string
    {
        $this->guard($user,$venue,$court);
        $path=tempnam(sys_get_temp_dir(),'mskba-venue-');
        if ($path===false) $this->fail('Не удалось создать временный архив.');
        $zip=new ZipArchive;
        $opened=false;
        try {
            if ($zip->open($path,ZipArchive::CREATE|ZipArchive::OVERWRITE)!==true) $this->fail('Не удалось открыть ZIP.');
            $opened=true;$total=0;
            $manifest=['format'=>self::FORMAT,'version'=>1,'kind'=>$court?'court':'venue','venue_alias'=>$venue->alias,'exported_at'=>now()->toIso8601String(),'courts'=>[]];
            $all=$venue->courts()->get();$aliases=$all->pluck('alias','id');
            if (!$court) {
                $record=['fields'=>$this->fields($venue,self::VENUE),'amenities'=>$venue->amenities()->pluck('amenities.alias')->all(),'tags'=>$venue->tags()->pluck('name')->all(),'media'=>$this->exportMedia($zip,$venue,['gallery'],$total)];
                if ($this->canBanner($user)) {
                    $record['banner']=$this->fields($venue,self::BANNER);
                    $record['media']+=$this->exportMedia($zip,$venue,['banner'],$total);
                }
                $manifest['venue']=$record;
            }
            foreach ($court?[$court]:$all as $item) {
                $fields=$this->fields($item,self::COURT);
                foreach ($fields['visual_settings']['passages']??[] as $i=>$passage) {
                    if (($passage['type']??null)==='passage') {
                        $alias=$aliases->get($passage['target_court_id']??null);
                        if (!$alias || $alias===$item->alias) $this->fail('Некорректный проход в зале '.$item->name);
                        $fields['visual_settings']['passages'][$i]['target_court_alias']=$alias;
                    }
                    unset($fields['visual_settings']['passages'][$i]['target_court_id']);
                }
                $manifest['courts'][]=['alias'=>$item->alias,'fields'=>$fields,'amenities'=>$item->amenities()->pluck('amenities.alias')->all(),'media'=>$this->exportMedia($zip,$item,self::COURT_MEDIA,$total)];
            }
            $json=json_encode($manifest,JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR);
            if (strlen($json)>524288 || !$zip->addFromString('manifest.json',$json)) $this->fail('Конфигурация слишком велика.');
            $ok=$zip->close();$opened=false;
            if (!$ok || filesize($path)>self::MAX_KB*1024) $this->fail('Архив не сохранён или больше 12 МБ. Экспортируйте залы отдельно.');
            return $path;
        } catch (Throwable $e) {
            if ($opened) $zip->close();
            @unlink($path);
            throw $e;
        }
    }

    private function exportMedia(ZipArchive $zip,Model $owner,array $collections,int &$total): array
    {
        $result=array_fill_keys($collections,[]);
        foreach ($owner->media()->whereIn('collection',$collections)->orderBy('sort_order')->orderBy('id')->get() as $m) {
            $result[$m->collection][]=[
                'file'=>$this->archiveImage($zip,$m->disk,$m->path,$total),
                'original'=>$m->original_path?$this->archiveImage($zip,$m->original_disk,$m->original_path,$total):null,
                ...$this->fields($m,['title','description','is_featured','sort_order','crop_applied']),
            ];
        }
        return $result;
    }

    private function archiveImage(ZipArchive $zip,?string $disk,?string $path,int &$total): array
    {
        if (!in_array($disk,['public','local'],true)||!$path||!Storage::disk($disk)->exists($path)) $this->fail('Отсутствует файл изображения или его хранилище не поддерживается.');
        $size=Storage::disk($disk)->size($path);
        if ($size>self::MAX_IMAGE||($total+=$size)>self::MAX_EXPANDED||$zip->numFiles>=255) $this->fail('Превышен лимит архива. Экспортируйте залы отдельно.');
        $bytes=Storage::disk($disk)->get($path);$info=$this->imageInfo($bytes);
        $name='media/'.($zip->numFiles+1).'.'.$info['ext'];
        if (!$zip->addFromString($name,$bytes)) $this->fail('Не удалось добавить изображение.');
        return ['entry'=>$name,'sha256'=>hash('sha256',$bytes)];
    }

    public function import(User $user,Venue $venue,string $path,?VenueCourt $court=null,bool $includeBanner=false): array
    {
        $this->guard($user,$venue,$court);
        if (!is_file($path)||filesize($path)>self::MAX_KB*1024) $this->fail('Выберите ZIP не более 12 МБ.');
        $zip=new ZipArchive;
        if ($zip->open($path,ZipArchive::RDONLY)!==true) $this->fail('Не удалось прочитать ZIP.');
        $written=[];
        try {
            $this->validateEntries($zip);
            try {$manifest=json_decode($zip->getFromName('manifest.json')?:'',true,64,JSON_THROW_ON_ERROR);}
            catch (\JsonException) {$this->fail('Некорректный manifest.json.');}
            if (!is_array($manifest)||($manifest['format']??null)!==self::FORMAT||($manifest['version']??null)!==1
                ||($manifest['kind']??null)!==($court?'court':'venue')||($manifest['venue_alias']??null)!==$venue->alias
                ||!is_array($manifest['courts']??null)||!array_is_list($manifest['courts'])) $this->fail('Архив другой площадки, типа или версии.');
            if ($includeBanner&&!$this->canBanner($user)) abort(403);
            return DB::transaction(function () use ($user,$venue,$court,$manifest,$includeBanner,$zip,&$written): array {
                $venue=Venue::query()->whereKey($venue->id)->lockForUpdate()->firstOrFail();
                $this->guard($user,$venue,$court);
                if ($venue->alias!==$manifest['venue_alias']) $this->fail('Алиас площадки изменился.');
                if ($includeBanner&&!$this->canBanner($user)) abort(403);
                $targets=$venue->courts()->lockForUpdate()->get()->keyBy('alias');
                $records=$manifest['courts'];
                if (count($records)>100||($court&&count($records)!==1)) $this->fail('Некорректный состав залов.');
                $seen=[];$plans=[];$usedImages=[];
                foreach ($records as $record) {
                    if (!is_array($record)||!is_string($record['alias']??null)) $this->fail('Отсутствует алиас зала.');
                    $alias=$record['alias'];$target=$targets->get($alias);
                    if (!$target||isset($seen[$alias])||($court&&(int)$court->id!==(int)$target->id)) $this->fail('Не найден соответствующий зал или повторяется алиас: '.$alias);
                    $seen[$alias]=true;
                    $fields=$this->courtFields($record['fields']??null,$target,$targets);
                    $ids=$this->amenityIds($record['amenities']??null,'court');
                    $media=$this->mediaPlan($zip,$record['media']??null,self::COURT_MEDIA,$usedImages);
                    if (($fields['visual_settings']['banner']['mode']??null)==='image'&&empty($media['court_banner'])) $this->fail('Нет изображения баннера зала '.$alias);
                    if (!empty($fields['visual_settings']['center_logo']['enabled'])&&empty($media['court_center_logo'])) $this->fail('Нет логотипа зала '.$alias);
                    $plans[]=[$target,$fields,$ids,$media];
                }
                $venuePlan=null;
                if (!$court) {
                    $r=$manifest['venue']??null;
                    if (!is_array($r)) $this->fail('Отсутствуют данные площадки.');
                    $fields=$this->validateFields($r['fields']??null,array_replace($this->descriptionRules(),['name'=>['required','string','min:3','max:255']]));
                    $ids=$this->amenityIds($r['amenities']??null,'venue');
                    $tags=Validator::make(['tags'=>$r['tags']??null],['tags'=>['present','array','max:100'],'tags.*'=>['string','max:80']])->validate()['tags'];
                    $collections=['gallery'];
                    if ($includeBanner&&array_key_exists('banner',$r)) {
                        $fields+=$this->validateFields($r['banner'],[
                            'banner_display_mode'=>['required',Rule::in(['top','background'])],
                            'banner_overlay_opacity'=>['present','nullable','integer','between:0,100'],
                            'banner_overlay_color'=>['present','nullable','string','max:500','regex:/\A[^<>{};]*\z/u'],
                        ]);$collections[]='banner';
                    }
                    $venuePlan=[$fields,$ids,$tags,$this->mediaPlan($zip,$r['media']??null,$collections,$usedImages)];
                }
                $images=0;
                foreach ($plans as [$target,$fields,$ids,$media]) {
                    $target->fill($fields)->save();
                    app(VenueCourtFacilitiesSynchronizer::class)->sync($target,$ids);
                    $images+=$this->applyMedia($zip,$target,$media,$written);
                }
                if ($venuePlan) {
                    [$fields,$ids,$tags,$media]=$venuePlan;
                    $venue->fill($fields)->save();
                    // Restore soft-deleted pivot rows as in VenueFacilitiesSynchronizer, without its rental effects.
                    DB::table('venue_amenities')->where('venue_id',$venue->id)->whereIn('amenity_id',$ids)->whereNotNull('deleted_at')->update(['deleted_at'=>null,'updated_at'=>now()]);
                    $venue->amenities()->sync($ids);
                    app(VenueTagSynchronizer::class)->sync($venue,$tags);
                    $images+=$this->applyMedia($zip,$venue,$media,$written);
                }
                $venue->increment('content_version');
                return ['courts'=>count($plans),'images'=>$images];
            });
        } catch (Throwable $e) {
            foreach ($written as [$disk,$file]) Storage::disk($disk)->delete($file);
            throw $e;
        } finally {$zip->close();}
    }

    private function validateEntries(ZipArchive $zip): void
    {
        if ($zip->numFiles<1||$zip->numFiles>256) $this->fail('Некорректное количество файлов ZIP.');
        $seen=[];$total=0;
        for ($i=0;$i<$zip->numFiles;$i++) {
            $entry=$zip->statIndex($i);$name=$entry['name']??'';$size=$entry['size']??-1;
            if (isset($seen[$name])||($name!=='manifest.json'&&!preg_match('#\Amedia/[1-9][0-9]{0,3}\.(jpg|png|webp)\z#D',$name))
                ||$size<1||$size>($name==='manifest.json'?524288:self::MAX_IMAGE)||($total+=$size)>self::MAX_EXPANDED) $this->fail('ZIP содержит недопустимые или слишком большие записи.');
            $seen[$name]=true;
        }
        if (!isset($seen['manifest.json'])) $this->fail('Нет manifest.json.');
        // Read entries by validated names only; never extract to a directory.
    }

    private function descriptionRules(): array
    {
        return ['name'=>['required','string','min:2','max:120'],'short_description'=>['present','nullable','string','max:500'],'full_description'=>['present','nullable','string','max:10000']];
    }

    private function validateFields(mixed $data,array $rules): array
    {
        if (!is_array($data)||array_diff(array_keys($data),array_keys($rules))) $this->fail('Архив содержит неподдерживаемые поля.');
        return Validator::make($data,$rules)->validate();
    }

    private function courtFields(mixed $data,VenueCourt $target,$targets): array
    {
        if (!is_array($data)) $this->fail('Нет конфигурации зала.');
        $visual=$data['visual_settings']??null;
        if (is_array($visual)&&isset($visual['passages'])) {
            if (!is_array($visual['passages'])) $this->fail('Некорректные проходы.');
            foreach ($visual['passages'] as $i=>$passage) {
                if (!is_array($passage)||array_key_exists('target_court_id',$passage)) $this->fail('В архиве запрещены локальные ID залов.');
                if (($passage['type']??null)==='passage') {
                    $alias=$passage['target_court_alias']??null;
                    $destination=is_string($alias)?$targets->get($alias):null;
                    if (!$destination||$destination->is($target)) $this->fail('Не найден зал назначения прохода.');
                    $visual['passages'][$i]['target_court_id']=$destination->id;
                }
                unset($visual['passages'][$i]['target_court_alias']);
            }
        }
        $data['visual_settings']=$visual;
        $rules=$this->descriptionRules()+[
            'environment'=>['present','nullable',Rule::enum(VenueCourtEnvironmentEnum::class)],
            'hoops_count'=>['present','nullable','integer',Rule::in([1,2])],
            'surface_type'=>['present','nullable',Rule::enum(VenueSurfaceTypeEnum::class)],
            'length_meters'=>['present','nullable','required_with:width_meters','numeric','between:1,200'],
            'width_meters'=>['present','nullable','required_with:length_meters','numeric','between:1,200'],
            'ceiling_height_meters'=>['present','nullable'],'marking_condition'=>['present','nullable'],'visual_settings'=>['present','nullable','array'],
        ];
        $fields=$this->validateFields($data,$rules);
        // Rental scope is never imported. Refuse physical changes contradicting it.
        if (($target->supports_halves||$target->allows_halves)&&(int)$fields['hoops_count']<2&&$fields['hoops_count']!==$target->hoops_count) $this->fail('Зал '.$target->name.' используется для аренды половин. Сначала согласуйте конфигурацию аренды.');
        return array_replace($fields,VenueCourtVisualConfiguration::attributes($fields,0));
    }

    private function amenityIds(mixed $aliases,string $scope): array
    {
        $aliases=Validator::make(['amenities'=>$aliases],['amenities'=>['present','array','max:150'],'amenities.*'=>['string','max:120','distinct']])->validate()['amenities'];
        $ids=Amenity::query()->where('scope',$scope)->where('is_active',true)->whereIn('alias',$aliases)->pluck('id','alias');
        if ($ids->count()!==count($aliases)) $this->fail('В целевой базе отсутствуют удобства: '.implode(', ',array_diff($aliases,$ids->keys()->all())));
        return $ids->values()->all();
    }

    private function mediaPlan(ZipArchive $zip,mixed $media,array $collections,array &$used): array
    {
        if (!is_array($media)) $this->fail('Нет списка изображений.');
        $result=[];
        foreach ($collections as $collection) {
            $items=$media[$collection]??null;
            if (!is_array($items)||!array_is_list($items)||count($items)>100||($collection!=='gallery'&&count($items)>1)) $this->fail('Некорректный список изображений: '.$collection);
            foreach ($items as $item) {
                $item=$this->validateFields($item,[
                    'file'=>['required','array'],'original'=>['present','nullable','array'],
                    'title'=>['present','nullable','string','max:255'],'description'=>['present','nullable','string','max:10000'],
                    'is_featured'=>['required','boolean'],'sort_order'=>['required','integer','between:0,65535'],
                    'crop_applied'=>['present','nullable','array'],
                ]);
                foreach (array_filter([$item['file'],$item['original']]) as $ref) {
                    $this->readImage($zip,$ref);
                    if (isset($used[$ref['entry']])) $this->fail('Повторная ссылка на файл изображения.');
                    $used[$ref['entry']]=true;
                }
                if ($item['crop_applied']!==null) {
                    $crop=$this->validateFields($item['crop_applied'],['x'=>['required','numeric','between:0,1'],'y'=>['required','numeric','between:0,1'],'width'=>['required','numeric','gt:0','max:1'],'height'=>['required','numeric','gt:0','max:1']]);
                    if ($crop['x']+$crop['width']>1.00001||$crop['y']+$crop['height']>1.00001) $this->fail('Некорректная область кадрирования.');
                }
                $result[$collection][]=$item;
            }
            $result[$collection]??=[];
        }
        return $result;
    }

    private function readImage(ZipArchive $zip,array $ref): array
    {
        $ref=$this->validateFields($ref,['entry'=>['required','string','regex:#\Amedia/[1-9][0-9]{0,3}\.(jpg|png|webp)\z#D'],'sha256'=>['required','string','regex:/\A[0-9a-f]{64}\z/D']]);
        $bytes=$zip->getFromName($ref['entry']);
        if (!is_string($bytes)||!hash_equals($ref['sha256'],hash('sha256',$bytes))) $this->fail('Отсутствует изображение или не совпадает контрольная сумма.');
        $info=$this->imageInfo($bytes);
        if (!str_ends_with($ref['entry'],'.'.$info['ext'])) $this->fail('Тип изображения не совпадает с расширением.');
        return [$bytes,$info];
    }

    private function imageInfo(?string $bytes): array
    {
        if (!$bytes||strlen($bytes)>self::MAX_IMAGE) $this->fail('Некорректный размер изображения.');
        $info=@getimagesizefromstring($bytes);$mime=$info['mime']??'';
        $ext=match($mime){'image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp',default=>null};
        if (!$ext||$info[0]<1||$info[1]<1||max($info[0],$info[1])>12000||(new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes)!==$mime) $this->fail('Поддерживаются только JPEG, PNG и WebP до 10 МБ.');
        return ['mime'=>$mime,'ext'=>$ext,'width'=>$info[0],'height'=>$info[1]];
    }

    private function applyMedia(ZipArchive $zip,Model $owner,array $media,array &$written): int
    {
        $count=0;
        foreach ($media as $collection=>$items) {
            $existing=$owner->media()->where('collection',$collection)->orderBy('sort_order')->orderBy('id')->lockForUpdate()->get();
            if ($existing->count()===count($items)&&$existing->values()->every(fn ($m,$i)=>$this->matches($m,$items[$i]))) continue;
            $new=[];
            foreach ($items as $item) {
                [$bytes,$info]=$this->readImage($zip,$item['file']);
                $base='venue-config-imports/'.($owner instanceof VenueCourt?'courts':'venues').'/'.$owner->getKey().'/'.Str::uuid();
                $path=$base.'.'.$info['ext'];$this->write('public',$path,$bytes,$written);
                $original=null;
                if ($item['original']) {
                    [$source,$sourceInfo]=$this->readImage($zip,$item['original']);
                    $original=$base.'-original.'.$sourceInfo['ext'];
                    $this->write('local',$original,$source,$written);
                }
                $new[]=['collection'=>$collection,'source'=>'upload','disk'=>'public','path'=>$path,
                    'original_disk'=>$original?'local':null,'original_path'=>$original,
                    'mime'=>$info['mime'],'width'=>$info['width'],'height'=>$info['height'],'size'=>strlen($bytes),
                    ...array_intersect_key($item,array_flip(['title','description','is_featured','sort_order','crop_applied']))];
            }
            // Retire old records, retaining physical files for manual recovery.
            foreach ($existing as $old) $old->delete();
            foreach ($new as $row) $owner->media()->create($row);
            $count+=count($new);
        }
        return $count;
    }

    private function matches(Model $m,array $item): bool
    {
        foreach (['title','description','is_featured','sort_order','crop_applied'] as $key) {
            if ($m->getAttribute($key)!=$item[$key]) return false;
        }
        return $this->matchesFile($m->disk,$m->path,$item['file'])
            &&($item['original']?$this->matchesFile($m->original_disk,$m->original_path,$item['original']):!$m->original_path);
    }

    private function matchesFile(?string $disk,?string $path,array $ref): bool
    {
        return in_array($disk,['local','public'],true)&&$path&&Storage::disk($disk)->exists($path)
            &&Storage::disk($disk)->size($path)<=self::MAX_IMAGE
            &&hash_equals($ref['sha256'],hash('sha256',Storage::disk($disk)->get($path)));
    }

    private function write(string $disk,string $path,string $bytes,array &$written): void
    {
        if (!Storage::disk($disk)->put($path,$bytes)) $this->fail('Не удалось записать изображение.');
        $written[]=[$disk,$path];
    }
}
