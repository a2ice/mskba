import {Vector3,MathUtils} from 'three';

const V=(...xyz)=>new Vector3(...xyz);
const spacing=.76;
const forward=angle=>V(Math.sin(angle),0,Math.cos(angle));
const lateral=angle=>V(Math.cos(angle),0,-Math.sin(angle));
const limit=(v,cfg)=>{
    v.x=MathUtils.clamp(v.x,-cfg.L/2+.34,cfg.L/2-.34);
    v.z=MathUtils.clamp(v.z,-cfg.W/2+.34,cfg.W/2-.34);
};

// A cross-stroke has endpoints on opposite sides of the figure.
// A normal movement vector originates at its centre.
export function crossStroke(x,y,dx,dy,ms){
    if(ms>350||Math.hypot(dx,dy)<26)return 0;
    const t=-(x*dx+y*dy)/(dx*dx+dy*dy);
    if(t<=0||t>=1||Math.hypot(x+t*dx,y+t*dy)>14)return 0;
    if(Math.abs(dx)>1.35*Math.abs(dy)&&x*(x+dx)<0&&Math.min(Math.abs(x),Math.abs(x+dx))>=8)return Math.sign(dx);
    if(Math.abs(dy)>1.35*Math.abs(dx)&&y*(y+dy)<0&&Math.min(Math.abs(y),Math.abs(y+dy))>=8)return 2;
    return 0;
}

export function runningFinish(feet,rings,course,dir,length,ms){
    if(ms>285||length<24)return null;
    const ring=rings.find(({center})=>{
        const to=center.clone().sub(feet).setY(0);
        return to.length()<=2.85&&to.normalize().dot(course)>.24&&to.dot(dir)>.63;
    });
    if(!ring)return null;
    const delta=ring.center.clone().sub(feet).setY(0);
    const along=delta.dot(dir),error=delta.addScaledVector(dir,-along).length();
    const dunk=length>=48&&along>=.32&&along<1.72&&error<.21;
    const travel=dunk?along-.32:MathUtils.clamp(along-.9,0,1.22);
    return {kind:dunk?2:1,dir,travel,ring,from:feet.clone()};
}

// Movement uses a swept circle so fast players cannot tunnel through another body.
export function createContact(id,athlete,peers){
    const feet=athlete.feet,shift=V(),delta=V(),seen=new Map();
    let blockedBy=0,window=0,waiting=0,stagger=0,recover=0,pushId=0,pushSerial=0;
    function recoil(dir,cfg){
        // Yield diagonally, preferring the side with room along the boundary.
        const side=V(dir.z,0,-dir.x);
        const choice=s=>{
            const end=feet.clone().addScaledVector(dir,.52).addScaledVector(side,s*.96);
            limit(end,cfg);
            return end.sub(feet);
        };
        const a=choice(1),b=choice(-1);
        shift.copy(a.lengthSq()>=b.lengthSq()?a:b);
        stagger=.36;recover=.94;
    }
    function tick(dt,cfg,carrying,defending){
        let near=false;recover=Math.max(0,recover-dt);
        window=Math.max(0,window-dt);waiting=Math.max(0,waiting-dt);
        for(const other of peers()){
            if(other.id===id||!other.visible)continue;
            delta.subVectors(other.feet,feet);
            const distance=delta.length();
            if(carrying&&distance<1.42&&delta.dot(lateral(athlete.heading))*athlete.side<-.13)near=true;
            if(!other.local){
                const [target,serial]=other.impulse;
                const prev=seen.get(other.id);seen.set(other.id,serial);
                if(prev!=null&&serial!==prev&&target===id&&distance<1.35&&!athlete.busy&&!stagger)
                    recoil(delta.clone().normalize().negate(),cfg);
            }
            if(distance<spacing&&distance>1e-6&&(!other.local||other.id<id)){
                feet.addScaledVector(delta,(distance-spacing)/distance);limit(feet,cfg);
            }
        }
        athlete.pressure(near,defending,dt);
        if(stagger>0){
            const fraction=Math.min(1,dt/stagger);
            feet.addScaledVector(shift,fraction);shift.multiplyScalar(1-fraction);
            stagger=Math.max(0,stagger-dt);limit(feet,cfg);
        }
    }
    function travel(dir,distance,cfg,manual=true){
        if(stagger||waiting)return 0;
        let hit=null;
        for(const other of peers()){
            if(other.id===id||!other.visible)continue;
            delta.subVectors(other.feet,feet);
            const dot=delta.dot(dir),sq=spacing**2-delta.lengthSq()+dot*dot;
            if(dot<=0||sq<0)continue;
            const first=Math.max(0,dot-Math.sqrt(sq));
            if(first>=distance)continue;
            hit=other;distance=first;
        }
        if(!hit||!manual)return distance;
        athlete.brace();
        if(window>0&&blockedBy===hit.id&&!hit.locked){
            pushId=hit.id;pushSerial=pushSerial%99+1;
            if(hit.local)hit.yieldTo(dir,cfg);
            waiting=hit.local ? .34 : .95;window=0;
        }else{
            blockedBy=hit.id;window=2.4;
        }
        return distance;
    }
    return {travel,tick,recoil,get waiting(){return waiting>0;},get recovering(){return recover>0;},get stagger(){return stagger>0;},
        get impulse(){return [pushId,pushSerial];},
        reset(){blockedBy=window=waiting=stagger=recover=pushId=pushSerial=0;seen.clear();}};
}

// Only standalone training uses a shared ball. No ownership changes cross the network.
export function createDuel(players,request){
    let enabled=false,idle=0,cooldown=0;
    const pair=players.slice(0,2);
    function toggle(value,index){
        if(enabled===value)return;
        enabled=value;idle=cooldown=0;
        const keep=pair.find(p=>p.carrying)??pair[index]??pair[0];
        for(const p of pair){
            p.guard(null);
            if(!enabled&&p.parked)p.restore();
            p.park(enabled&&p!==keep);
        }
        request();
    }
    function update(dt,selected){
        if(!enabled)return false;
        const owner=pair.find(p=>!p.parked),defender=pair.find(p=>p.parked);
        if(!owner||!defender)return false;
        cooldown=Math.max(0,cooldown-dt);
        if(!owner.carrying){
            defender.guard(null);idle=0;
            if(owner.loose&&!cooldown&&selected===defender.id-1&&
               defender.feet.distanceToSquared(owner.ball.clone().setY(0))<.595**2){
                const point=owner.ball.clone();
                owner.park(true);defender.take(point,false);
            }
            return owner.loose&&cooldown>0;
        }
        const offset=defender.feet.clone().sub(owner.feet);
        const distance=offset.length();
        const facing=forward(owner.heading);
        const exposed=offset.normalize().dot(facing)>.6;
        const manual=selected===defender.id-1;
        const defend=!manual&&!defender.recovering&&!defender.locked&&!owner.locked&&!cooldown;
        if(defend){
            // Close down the ball side, without circling through the attacker.
            const goal=owner.feet.clone().addScaledVector(offset,.87);
            if(distance>1.3)goal.addScaledVector(lateral(owner.heading),owner.side*.24);
            defender.guard(goal,owner.feet);
        }else defender.guard(null);
        idle=defend&&exposed&&distance<1.12&&owner.idle?idle+dt:0;
        if(idle>2.2){
            idle=0;cooldown=1.4;
            defender.guard(null);
            if(Math.random()<.5){
                owner.park(true);defender.take(null,true);
            }else owner.knock(lateral(owner.heading).multiplyScalar(owner.side*3.1).addScaledVector(facing,1.2));
        }
        return true;
    }
    return {toggle,update,get enabled(){return enabled;}};
}
