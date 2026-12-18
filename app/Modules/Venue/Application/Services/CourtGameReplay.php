<?php

namespace App\Modules\Venue\Application\Services;

use App\Modules\Venue\Domain\Models\VenueCourt;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/** Temporary, anonymous scene timelines, not video or a multiplayer session. */
final class CourtGameReplay
{
    private const MAX_MS = 300000;
    private const MAX_CHUNKS = 64;
    private const MAX_FRAMES = 2400;
    private function cache() { return Cache::store('redis'); }
    private function prefix(VenueCourt $court): string { return 'court-replay:v1:'.$court->id.':'; }
    private function ttl() { return now()->addDays(7); }
    private function key(VenueCourt $court, string $id): string { return $this->prefix($court).$id; }

    public function start(VenueCourt $court, int $user, int $recorder, ?array $appearance=null): array
    {
        $pending=$this->prefix($court).'pending:'.$user;
        return $this->cache()->lock($pending.':lock',10)->block(3,function()use($court,$user,$recorder,$pending,$appearance){
            $old=$this->cache()->get($pending);
            if($old){
                $key=$this->key($court,$old);
                $this->cache()->lock($key.':lock',10)->block(3,function()use($key){
                    $meta=$this->cache()->get($key);
                    if($meta&&!$meta['finished'])$this->forget($key,$meta);
                });
            }
            $id=(string)Str::uuid();
            $this->cache()->put($this->key($court,$id),[
                'owner'=>$user,'recorder'=>$recorder,'appearance'=>$appearance,'createdAt'=>now()->getTimestampMs(),
                'chunks'=>0,'count'=>0,'duration'=>0,'finished'=>false,
            ],now()->addHour());
            $this->cache()->put($pending,$id,now()->addHour());
            return ['id'=>$id,'maxMs'=>self::MAX_MS];
        });
    }

    private function forget(string $key,array $meta): void
    {
        for($i=0;$i<$meta['chunks'];$i++)$this->cache()->forget($key.':'.$i);
        $this->cache()->forget($key);
    }

    private function number(mixed $n, float $min, float $max): float
    {
        abort_unless(is_int($n)||is_float($n),422,'Некорректное число в записи.');
        abort_unless(is_finite((float)$n)&&$n >= $min && $n <= $max,422,'Кадр вне допустимых границ.');
        return round((float)$n,3);
    }

    private function vector(mixed $value, int $size, float $min=-100, float $max=100): array
    {
        abort_unless(is_array($value)&&array_is_list($value)&&count($value)===$size,422,'Некорректный вектор записи.');
        return array_map(fn($n)=>$this->number($n,$min,$max),$value);
    }

    private function frame(array $sample): array
    {
        $time=(int)$this->number($sample['t']??null,0,self::MAX_MS);
        $slots=$sample['slots']??null;
        abort_unless(is_array($slots)&&array_is_list($slots)&&count($slots)>=1&&count($slots)<=17,422,'Некорректный состав записи.');
        $seen=[];$clean=[];
        foreach($slots as $slot){
            abort_unless(is_array($slot)&&is_array($slot['frame']??null),422);
            $f=$slot['frame'];$id=(int)$this->number($f['ballId']??null,1,17);
            abort_if(isset($seen[$id]),422);$seen[$id]=true;
            $gesture=$f['gesture']??[0,1,0];
            abort_unless(is_array($gesture)&&count($gesture)>=3&&count($gesture)<=6,422);
            $number=(string)($slot['number']??'01');
            abort_unless(preg_match('/^[0-9]{1,3}$/D',$number),422);
            $out=[
                'ballId'=>$id,'athlete'=>$this->vector($f['athlete']??null,7),
                'position'=>$this->vector($f['position']??null,3),
                'velocity'=>$this->vector($f['velocity']??null,3),
                'motion'=>$this->vector($f['motion']??null,is_array($f['motion']??null)&&count($f['motion'])===17?17:10),
                'defense'=>$this->vector($f['defense']??[0,0],2,0,1),
                'gesture'=>$this->vector($gesture,count($gesture),-1,1),
                'lift'=>$this->number($f['lift']??0,0,3),
                'energy'=>$this->number($f['energy']??100,0,100),
                'spin'=>$this->number($f['spin']??0,-10000000,10000000),
                'dribbleClock'=>$this->number($f['dribbleClock']??0,0,10000000),
                'score'=>(int)$this->number($f['score']??0,0,100000),
                'resetSerial'=>(int)$this->number($f['resetSerial']??0,0,1000000000),
                'ring'=>isset($f['ring'])?(int)$this->number($f['ring'],0,1):null,
                'warmup'=>$this->number($f['warmup']??0,0,14.4),
            ];
            foreach(['held','dribbling','flying','quickRelease','energyResting','energyForced'] as $flag)$out[$flag]=($f[$flag]??false)===true;
            $rest=isset($slot['rest'])?$this->vector($slot['rest'],11,-6.3,6.3):null;
            $pose=$slot['pose']??null;
            if($pose!==null){
                abort_unless(is_array($pose),422);
                $pose=['standing'=>$this->number($pose['standing']??0,0,1),'selfie'=>($pose['selfie']??false)===true,
                    'talkGesture'=>$this->number($pose['talkGesture']??0,0,1),'talkSide'=>$this->number($pose['talkSide']??1,-1,1),
                    'expression'=>in_array($pose['expression']??null,['neutral','smile','grin','surprise','serious','wink','sad','angry'],true)?$pose['expression']:'neutral',
                    'fallX'=>$this->number($pose['fallX']??0,-1.7,1.7),'fallZ'=>$this->number($pose['fallZ']??0,-1.7,1.7),
                    'fallHeight'=>$this->number($pose['fallHeight']??0,0,3),'fallRecover'=>$this->number($pose['fallRecover']??0,0,1),
                    'fallPhase'=>$this->number($pose['fallPhase']??0,0,2),'fallFront'=>$this->number($pose['fallFront']??0,-1,1),'fallSide'=>$this->number($pose['fallSide']??0,-1,1),
                    'photoGesture'=>in_array($pose['photoGesture']??null,['victory','horns','thumb'],true)?$pose['photoGesture']:null,
                    'photoGestureWeight'=>$this->number($pose['photoGestureWeight']??0,0,1),
                    'phoneCall'=>$this->number($pose['phoneCall']??0,0,1),'phoneAside'=>$this->number($pose['phoneAside']??0,0,1),
                    'shove'=>$this->number($pose['shove']??0,0,1),'shoveStrength'=>$this->number($pose['shoveStrength']??0,0,1),
                    'shoveHand'=>$this->number($pose['shoveHand']??1,-1,1),
                    'photoTarget'=>isset($pose['photoTarget'])?$this->vector($pose['photoTarget'],3):null,'phoneDrop'=>isset($pose['phoneDrop'])?$this->vector($pose['phoneDrop'],3):null,'pickupBend'=>$this->number($pose['pickupBend']??0,0,1),'fallLegs'=>($pose['fallLegs']??false)===true];
            }
            $style=[];
            $allowed=[
                'gender'=>['male','female'],'chest_volume'=>['small','medium','large','full'],
                'uniform_kit'=>['street_black','mskba_light','city_night'],
                'skin_tone'=>['porcelain','light','warm','tan','brown','deep'],
                'hair_color'=>['black','dark_brown','brown','blond','ginger','gray'],
                'headwear'=>['none','cap','santa'],
                'hairstyle'=>['male_bald','male_buzz','male_short','male_curls','female_ponytail','female_bob','female_curls'],
                'facial_hair'=>['none','short_beard','full_beard','goatee','mustache'],
            ];
            foreach($allowed as $field=>$values){
                $value=$slot['style'][$field]??null;
                if(in_array($value,$values,true))$style[$field]=$value;
            }
            $clean[]=['style'=>(object)$style,'actor'=>($slot['actor']??false)===true,'parked'=>($slot['parked']??false)===true,'striped'=>($slot['striped']??false)===true,
                'number'=>$number,'height'=>$this->number($slot['height']??1,.65,1.35),'width'=>$this->number($slot['width']??1,.65,1.5),
                'uniform'=>in_array($slot['uniform']??null,['street_black','mskba_light','city_night'],true)?$slot['uniform']:'street_black',
                'rest'=>$rest,'pose'=>$pose,'frame'=>$out];
        }
        $camera=$sample['camera']??null;
        abort_unless(is_array($camera),422,'Отсутствует камера записи.');
        return ['t'=>$time,'slots'=>$clean,'camera'=>['position'=>$this->vector($camera['position']??null,3),'direction'=>$this->vector($camera['direction']??null,3,-1.001,1.001),'selfie'=>($camera['selfie']??false)===true,'clip'=>(int)$this->number($camera['clip']??0,0,10),'wide'=>($camera['wide']??false)===true],
            'score'=>isset($sample['score'])?$this->vector($sample['score'],2,0,100000):null];
    }

    public function append(VenueCourt $court,int $user,string $id,int $index,array $frames): array
    {
        $key=$this->key($court,$id);
        return $this->cache()->lock($key.':lock',10)->block(3,function()use($key,$user,$index,$frames){
            $meta=$this->cache()->get($key);
            abort_unless($meta&&$meta['owner']===$user,404);
            if($index<$meta['chunks'])return ['count'=>$meta['count'],'duration'=>$meta['duration']];
            abort_if($meta['finished']||$index!==$meta['chunks']||$index>=self::MAX_CHUNKS||$meta['count']+count($frames)>self::MAX_FRAMES,409,'Лимит или порядок кадров записи.');
            $clean=[];$last=$meta['count']?$meta['duration']:-1;
            foreach($frames as $frame){
                $next=$this->frame($frame);abort_unless($next['t']>$last,422,'Нарушена последовательность кадров.');
                $last=$next['t'];$clean[]=$next;
            }
            $packed=gzencode(json_encode($clean,JSON_THROW_ON_ERROR),6);
            abort_if(strlen($packed)>500000,413);
            $this->cache()->put($key.':'.$index,$packed,now()->addHour());
            $meta['chunks']++;$meta['count']+=count($clean);$meta['duration']=$last;
            $this->cache()->put($key,$meta,now()->addHour());
            return ['count'=>$meta['count'],'duration'=>$last];
        });
    }

    public function finish(VenueCourt $court,int $user,string $id): array
    {
        $key=$this->key($court,$id);$latest=$this->prefix($court).'latest';
        return $this->cache()->lock($latest.':lock',10)->block(3,function()use($key,$latest,$id,$user){
            return $this->cache()->lock($key.':lock',10)->block(3,function()use($key,$latest,$id,$user){
                $meta=$this->cache()->get($key);abort_unless($meta&&$meta['owner']===$user,404);
                abort_if($meta['count']<2,422,'Запись слишком короткая.');
                $old=$this->cache()->get($latest);
                if($old&&$old['createdAt']>$meta['createdAt']){
                    $this->forget($key,$meta);
                    return ['id'=>$id,'duration'=>$meta['duration'],'latest'=>false];
                }
                for($i=0;$i<$meta['chunks'];$i++){
                    $packed=$this->cache()->get($key.':'.$i);abort_unless($packed,410,'Часть записи недоступна.');
                    $this->cache()->put($key.':'.$i,$packed,$this->ttl());
                }
                $meta['finished']=true;$this->cache()->put($key,$meta,$this->ttl());
                $this->cache()->put($latest,['id'=>$id,'createdAt'=>$meta['createdAt']],$this->ttl());
                if($old&&$old['id']!==$id){
                    $oldKey=substr($latest,0,-6).$old['id'];
                    $oldMeta=$this->cache()->get($oldKey);
                    if($oldMeta&&$oldMeta['finished'])$this->forget($oldKey,$oldMeta);
                }
                return ['id'=>$id,'duration'=>$meta['duration'],'latest'=>true];
            });
        });
    }

    public function latest(VenueCourt $court,?string $known=null,?int $viewer=null): ?array
    {
        $pointer=$this->cache()->get($this->prefix($court).'latest');
        if(!$pointer)return null;
        $id=$pointer['id'];$key=$this->key($court,$id);$meta=$this->cache()->get($key);
        if(!$meta||!$meta['finished'])return null;
        $result=['id'=>$id,'createdAt'=>$meta['createdAt'],'duration'=>$meta['duration'],'recorder'=>$meta['recorder']];
        if($viewer!==null&&$meta['owner']===$viewer){
            $result['own']=true;
            if(isset($meta['appearance']))$result['ownerAppearance']=$meta['appearance'];
        }
        if($known===$id)return $result;
        // Return compressed chunks; never inflate 2,400 × 17 PHP arrays in memory.
        $chunks=[];
        for($i=0;$i<$meta['chunks'];$i++){
            $packed=$this->cache()->get($key.':'.$i);
            if(!$packed)return null;
            $chunks[]=$packed;
        }
        return $result+['chunks'=>$chunks];
    }
}
