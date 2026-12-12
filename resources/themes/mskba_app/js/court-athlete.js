import * as THREE from 'three';
import {createPlayer} from './court-player-model.js';

const V=(...xyz)=>new THREE.Vector3(...xyz);
const up=V(0,1,0), hand=V(-.424,1.05,.398);
const radius=Math.hypot(hand.x,hand.z);
const smooth=t=>THREE.MathUtils.smoothstep(t,0,1);
const angle=v=>Math.atan2(v.x,v.z);
const wrap=t=>Math.atan2(Math.sin(t),Math.cos(t));
export const releaseTime=.66;

// One local controller per ball. Spectators use the same pose from the playback buffer.
export function createAthlete(parent,id,accent){
    const feet=V(), grip=V(), offset=V(), direction=V();
    let model=null,ring=null,shade=null,heading=0,stride=0,gait=0,pickup=-1,shot=-1,time=0;
    function build(){
        model=createPlayer(id,accent);
        ring=new THREE.Mesh(new THREE.RingGeometry(.46,.51,40),new THREE.MeshBasicMaterial({color:accent,side:THREE.DoubleSide,toneMapped:false}));
        shade=new THREE.Mesh(new THREE.CircleGeometry(.37,24),new THREE.MeshBasicMaterial({color:0x151515,opacity:.11,transparent:true,depthWrite:false}));
        ring.rotation.x=shade.rotation.x=-Math.PI/2;
        parent.add(model.root,ring,shade);
    }
    function reset(home,cfg){
        feet.copy(home).setY(0);
        feet.x+=(id===2?1:-1)*Math.min(3,cfg.L*.22);
        heading=angle(direction.subVectors(home,feet));
        stride=gait=0;pickup=shot=-1;
    }
    function face(vector){heading=angle(vector);}
    function release(){return V(0,2.225,.32).applyAxisAngle(up,heading).add(feet);}
    function walk(vector,metres,dt){
        const speed=dt>0?metres/dt:0;
        gait+=(Math.min(1,speed/1.6)-gait)*(1-Math.exp(-dt*20));
        if(gait<.002)gait=0;
        if(!metres)return;
        heading=wrap(heading+THREE.MathUtils.clamp(wrap(angle(vector)-heading),-12*dt,12*dt));
        feet.addScaledVector(vector,metres);
        stride=(stride+metres/1.34)%1;
    }
    function stopAtBall(pos,dir,distance){
        direction.subVectors(pos,feet).setY(0);
        const along=direction.dot(dir);
        const square=radius*radius-direction.lengthSq()+along*along;
        if(along<=0||square<0)return distance;
        return Math.min(distance,Math.max(0,along-Math.sqrt(square)));
    }
    function collect(pos){
        direction.subVectors(pos,feet).setY(0);
        if(direction.length()>radius+.015)return false;
        // Put the right hand over the stationary ball before lifting it.
        heading=wrap(angle(direction)-angle(hand));
        feet.copy(pos).sub(offset.copy(hand).applyAxisAngle(up,heading)).setY(0);
        pickup=0;
        return true;
    }
    function tick(dt){
        if(pickup>=0&&(pickup+=dt)>=1.32)pickup=-1;
        if(shot>=0&&(shot+=dt)>=1.48)shot=-1;
    }
    function poseParams(dribbling,held,clock){
        const bend=pickup<0?0:Math.sin(Math.PI*pickup/1.32)**2;
        let reach=pickup>=0?smooth(pickup/.6):dribbling||held?1:0;
        const beat=dribbling ? .5-.5*Math.cos(Math.PI*2*clock/.48):0;
        let gather=0,extend=0,follow=0,dip=0,jump=0;
        grip.copy(hand);
        if(pickup>=0)grip.y=.12+.93*smooth((pickup-.66)/.66);
        if(dribbling){
            const phase=(clock/.48+.5)%1;
            grip.y=.12+.93*4*phase*(1-phase);
        }
        if(shot>=0){
            gather=smooth((shot-.05)/.28)*(1-smooth((shot-1.04)/.44));
            extend=smooth((shot-.42)/.24);
            follow=smooth((shot-.63)/.13);
            dip=Math.sin(Math.PI*THREE.MathUtils.clamp((shot-.06)/.44,0,1))**2+
                .48*Math.sin(Math.PI*THREE.MathUtils.clamp((shot-.88)/.22,0,1))**2;
            jump=.19*Math.max(0,1-((shot-.69)/.22)**2);
            reach=1-smooth((shot-.34)/.21);
            grip.lerp(V(-.078,1.35,.405),smooth((shot-.06)/.29));
            grip.lerp(V(-.074,1.77,.314),smooth((shot-.34)/.18));
            grip.lerp(V(0,2.035,.32),smooth((shot-.52)/.14));
        }
        return {time,walking:gait,stride,reach,bend,ball:grip,beat,gather,extend,dip,follow,jump};
    }
    function carry(pos,dribbling,clock){
        const {jump}=poseParams(dribbling,true,clock);
        pos.copy(grip).applyAxisAngle(up,heading).add(feet);pos.y+=jump;
    }
    function render(dt,selected,dribbling,held,clock,visible){
        if(!visible){if(model)model.root.visible=shade.visible=ring.visible=false;return;}
        if(!model)build();
        time+=dt;
        const params=poseParams(dribbling,held,clock);
        model.root.visible=shade.visible=true;
        model.root.position.copy(feet).y=params.jump;
        model.root.rotation.y=heading;model.pose(params);
        shade.position.copy(feet).y=.068;
        ring.position.copy(feet).y=.071;
        ring.visible=selected;
        if(selected)ring.material.color.set(held?0x36b96b:accent);
    }
    function snapshot(){
        return [feet.x,feet.z,heading,stride,gait,pickup,shot].map(n=>Math.round(n*1000)/1000);
    }
    function replay(a,b=a,t=0){
        if(!a?.athlete)return false;
        const from=a.athlete.map(Number),to=b?.athlete?.map(Number)??from;
        if(a.resetSerial!==b.resetSerial)t=0;
        const blend=i=>THREE.MathUtils.lerp(from[i],to[i],t);
        feet.set(blend(0),0,blend(1));
        heading=from[2]+wrap(to[2]-from[2])*t;
        stride=from[3]+((to[3]-from[3]+1.5)%1-.5)*t;
        gait=blend(4);
        pickup=from[5]<0||to[5]<0?from[5]:blend(5);
        shot=from[6]<0||to[6]<0?from[6]:blend(6);
        return true;
    }
    function dispose(){
        if(!model)return;
        const resources=new Set();
        for(const node of [model.root,ring,shade]){
            parent.remove(node);
            node.traverse(obj=>{
                if(!obj.isMesh)return;
                resources.add(obj.geometry);resources.add(obj.material);
                if(obj.material.map)resources.add(obj.material.map);
                if(obj.isInstancedMesh)obj.dispose();
            });
        }
        resources.forEach(r=>r.dispose());
    }
    return {feet,reset,walk,stopAtBall,collect,tick,face,release,carry,render,snapshot,replay,dispose,
        startShot(){shot=0;},get picking(){return pickup>=0;},
        get preparing(){return shot>=0&&shot<releaseTime;},
        get busy(){return pickup>=0||shot>=0;},get moving(){return gait>0;}};
}
