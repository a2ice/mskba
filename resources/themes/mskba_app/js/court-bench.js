import * as T from 'three';
import {createAthlete} from './court-athlete.js';

const V=(...xyz)=>new T.Vector3(...xyz);
const angle=v=>Math.atan2(v.x,v.z);
const wrap=a=>Math.atan2(Math.sin(a),Math.cos(a));
const random=(a,b)=>a+Math.random()*(b-a);
const smooth=(a,b,dt)=>T.MathUtils.lerp(a,b,1-Math.exp(-dt*5));

export function createCourtBench(scene,request){
    const group=new T.Group();scene.add(group);
    const actors=new Map();
    let seats=[],fallback=null;
    function clear(){
        for(const actor of actors.values())actor.model.dispose();
        actors.clear();if(fallback)fallback.visible=false;
    }
    function remove(id){
        const actor=actors.get(id);
        if(!actor)return;
        actor.model.dispose();actors.delete(id);
        if(fallback&&!actors.size)fallback.visible=false;
    }
    function disposeFallback(){
        if(!fallback)return;
        group.remove(fallback);
        fallback.traverse(o=>{if(o.isMesh){o.geometry.dispose();o.material.dispose();}});
        fallback=null;
    }
    function rebuild(cfg,model){
        clear();disposeFallback();seats=[];
        model.updateMatrixWorld(true);
        model.traverse(o=>{
            if(o.name!=='bench-seat'||!o.isMesh)return;
            const center=o.getWorldPosition(V()),short=o.userData.orientation==='short';
            const inward=short?V(-Math.sign(center.x)||1,0,0):V(0,0,-Math.sign(center.z)||1);
            const length=short?o.geometry.parameters.depth:o.geometry.parameters.width;
            const count=Math.floor(length/.84);
            for(let i=0;i<count;i++){
                const offset=(i-(count-1)/2)*.84;
                const point=center.clone().add(short?V(0,0,offset):V(offset,0,0)).setY(0);
                seats.push({point,inward,top:center.y+o.geometry.parameters.height/2});
            }
        });
        // Some real courts have no bench amenity. A temporary game-only
        // bench gives the spectators somewhere to sit, without saving a venue change.
        if(seats.length<3){
            fallback=new T.Group();group.add(fallback);fallback.visible=false;
            const center=V(0,0,cfg.W/2-.65);
            const box=(w,h,d,x,y,z,color)=>{
                const m=new T.Mesh(new T.BoxGeometry(w,h,d),new T.MeshStandardMaterial({color,roughness:.8}));
                m.position.set(x,y,z);fallback.add(m);
            };
            box(2.7,.12,.43,center.x,.49,center.z,0x927457);
            for(const x of [-1.12,1.12])box(.13,.43,.33,x,.215,center.z,0x4c5055);
            for(const x of [-.84,0,.84])seats.push({point:V(x,0,center.z),inward:V(0,0,-1),top:.55,temporary:true});
        }
    }
    function send(player,build,style){
        if(!seats.length||!player)return false;
        remove(player.id);
        const occupied=new Set([...actors.values()].map(a=>a.seat));
        const seat=seats.filter(s=>!occupied.has(s)).sort((a,b)=>a.point.distanceToSquared(player.feet)-b.point.distanceToSquared(player.feet))[0];
        if(!seat)return false;
        const model=createAthlete(group,player.id,['#e98a32','#428eea','#48aa6d','#bc4545'][player.id-1],request);
        model.configure(build,style);model.feet.copy(player.feet);model.orient(V(Math.sin(player.heading),0,Math.cos(player.heading)));
        const actor={id:player.id,model,seat,phase:'walk',sit:0,rest:0,phone:0,talk:0,headYaw:0,clock:0,delay:random(1.8,5.8),kind:'watch',target:null,flash:0};
        actors.set(player.id,actor);if(seat.temporary&&fallback)fallback.visible=true;
        request();return true;
    }
    function setAction(a,kind,time){
        a.kind=kind;a.delay=time;a.clock=0;a.target=null;
    }
    function choose(a){
        const n=Math.random();
        if(n<.37)setAction(a,'watch',random(3,8));
        else if(n<.60)setAction(a,'rest',random(2.5,6.5));
        else if(n<.79){
            const neighbors=[...actors.values()].filter(b=>b!==a&&b.phase==='seated'&&b.seat.point.distanceTo(a.seat.point)<1.9);
            if(!neighbors.length){setAction(a,'watch',random(2,5));return;}
            const b=neighbors[Math.floor(Math.random()*neighbors.length)];
            setAction(a,'talk',random(1.5,3.8));a.target=b;
            if(b.kind==='watch'&&Math.random()<.66){setAction(b,'reply',random(2.5,4.2));b.target=a;}
        }else setAction(a,n<.91?'photo':'video',n<.91?random(2.5,4):random(4,9));
    }
    function update(dt,watch){
        if(!actors.size)return false;
        for(const a of actors.values()){
            const {model,seat}=a;
            if(a.phase==='walk'){
                const delta=seat.point.clone().sub(model.feet);
                const distance=delta.length();
                model.walk(distance>.005?delta.normalize():V(),Math.min(distance,1.45*dt),dt);
                if(distance<.025){a.phase='sit';a.clock=0;model.feet.copy(seat.point);}
            }else{
                model.walk(V(),0,dt);
                model.orient(seat.inward);
                if(a.phase==='sit'){
                    a.sit=Math.min(1,a.sit+dt/.6);
                    if(a.sit>=1){a.phase='seated';a.clock=0;}
                }else{
                    a.delay-=dt;a.clock+=dt;
                    if(a.delay<=0)choose(a);
                    if(a.kind==='photo'&&a.clock>=1.15&&a.clock-dt<1.15)a.flash=.105;
                    a.flash=Math.max(0,a.flash-dt);
                    const look=a.target&&actors.has(a.target.id)?a.target.model.feet:watch;
                    const yaw=look?T.MathUtils.clamp(wrap(angle(look.clone().sub(model.feet))-angle(seat.inward)),-1.2,1.2):0;
                    a.headYaw=smooth(a.headYaw,a.kind==='rest'?0:yaw,dt);
                    a.rest=smooth(a.rest,a.kind==='rest'?1:0,dt);
                    a.phone=smooth(a.phone,a.kind==='photo'||a.kind==='video'?1:0,dt);
                    a.talk=smooth(a.talk,a.kind==='talk'||a.kind==='reply'&&a.clock>1?1:0,dt);
                }
            }
            model.tick(dt);
            model.render(dt,false,false,false,0,true,{sit:a.sit,hip:(seat.top+.10)/(model.height/1.85),rest:a.rest,headYaw:a.headYaw,phone:a.phone,talk:a.talk,flash:a.flash/.105});
        }
        return true;
    }
    return {rebuild,send,remove,clear,update,get active(){return actors.size>0;},dispose(){clear();disposeFallback();scene.remove(group);}};
}
