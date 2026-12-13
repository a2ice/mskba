import {Vector3,MathUtils} from 'three';
import {catchInReach} from './court-athlete.js';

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

const levels=[
    {speed:2.55,delay:1.55,steal:3.1,skill:4},
    {speed:3.65,delay:.95,steal:2.15,skill:6.5},
    {speed:4.85,delay:.55,steal:1.35,skill:9},
];

// A local bot borrows the second simulation slot, never a network membership.
export function createDuel([human,bot],request){
    let mode=null,level=1,idle=0,cooldown=0,attack=0,looseTime=0,choice=null,reacted=false,jumpShot=null,reboundDelay=0;
    function transfer(from,to,controlled){
        const point=from.ball.clone();
        from.park(true);to.take(point,controlled);
        cooldown=.65;idle=attack=looseTime=0;jumpShot=null;
    }
    function configure(next,difficulty=level){
        level=levels[difficulty]?Number(difficulty):1;
        if(next===mode)return;
        bot.guard(null);idle=attack=looseTime=cooldown=0;choice=null;reacted=false;jumpShot=null;reboundDelay=0;
        if(!next){
            if(human.parked)transfer(bot,human,true);
            bot.park(false);
        }else if(!mode){
            bot.restore();bot.park(true);
        }else if(next!=='full'&&human.parked){
            transfer(bot,human,true);
        }
        mode=next;request();
    }
    function steal(){
        if(!mode||!bot.carrying||bot.locked||cooldown||bot.feet.distanceTo(human.feet)>human.reachRadius)return;
        const to=bot.feet.clone().sub(human.feet).normalize();
        if(to.dot(forward(human.heading))<.15)return;
        bot.guard(null);transfer(bot,human,true);
    }
    function startJumpShot(dir){
        bot.guard(null);
        if(bot.jump())jumpShot=dir.clone();
        else bot.shoot(dir,0);
    }
    function pursueRebound(owner,dt,spec){
        if(!owner.airborne||bot.carrying||bot.locked||bot.recovering||owner===bot&&owner.flightAge<.42)return false;
        if(bot.jumping)return true;
        reboundDelay=Math.max(0,reboundDelay-dt);
        const velocity=owner.ballVelocity;
        if(!velocity)return false;
        // Look ahead through the same gravity as the ball simulation.
        // No teleport and no automatic possession outside actual hand reach.
        const future=t=>owner.ball.clone().addScaledVector(velocity,t).add(V(0,-4.905*t*t,0));
        for(let t=.28;bot.underBasket&&t<=.70;t+=.06){
            const point=future(t);
            const aim=point.clone().sub(bot.feet).setY(0);
            const heading=Math.atan2(aim.x,aim.z);
            const flight=t-.24;
            const lift=4.905*flight*(.66-flight);
            if(point.y<bot.height*.88||!catchInReach(point,velocity.clone().add(V(0,-9.81*t,0)),bot.feet,heading,bot.height,lift,true))continue;
            if(reboundDelay>0)return true;
            reboundDelay=.65;
            bot.guard(bot.feet.clone(),point,spec.speed);
            if(Math.random()<[.60,.80,.95][level])bot.jump();
            return true;
        }
        // Move toward a reachable descending ball, rather than waiting
        // underneath the rim or letting a pass strike the head.
        if(velocity.y<0||owner.passing){
            const point=future(.30);
            const delta=point.clone().sub(bot.feet).setY(0);
            if(point.y>.48&&point.y<bot.height+.90&&delta.length()<3.0){
                const goal=point.clone().setY(0);
                if(delta.length()>.01)goal.addScaledVector(delta.normalize(),-.45);
                bot.guard(goal,point,spec.speed);
                return true;
            }
        }
        return false;
    }
    function update(dt){
        if(!mode)return false;
        const spec=levels[level];
        cooldown=Math.max(0,cooldown-dt);
        const owner=human.parked?bot:human;
        const other=owner===human?bot:human;
        if(jumpShot){
            if(owner!==bot||!bot.carrying)jumpShot=null;
            else{
                if(bot.lift>=.47||!bot.jumping){
                    const dir=jumpShot;jumpShot=null;bot.shoot(dir,0);
                }
                return true;
            }
        }

        if((mode==='partner'||mode==='full')&&pursueRebound(owner,dt,spec))return true;
        if(mode==='partner'){
            if(owner.passing){
                if(other===bot)bot.guard(bot.feet.clone(),owner.ball,spec.speed);
                return true;
            }
            if(!owner.carrying){
                choice=null;attack=0;
                if(owner.loose){
                    const goal=owner.ball.clone().setY(0);
                    if(other===bot&&bot.feet.distanceTo(goal)<.595)transfer(owner,bot,false);
                    else if(other===human&&human.feet.distanceTo(goal)<.595)transfer(owner,human,false);
                    else bot.guard(goal,goal,spec.speed);
                }else bot.guard(null);
                return true;
            }
            if(owner===human){
                choice=null;attack=0;
                const offset=human.feet.clone().sub(bot.feet);
                const goal=bot.feet.clone();
                if(offset.length()<2.4)goal.addScaledVector(offset.normalize(),-1.6);
                bot.guard(goal,human.feet,spec.speed);
                return true;
            }
            if(bot.locked){bot.guard(null);return true;}
            attack+=dt;
            if(choice===null)choice=Math.random();
            const to=human.feet.clone().sub(bot.feet);
            const facing=forward(human.heading).dot(to.clone().normalize().negate())>.35;
            if(choice<.5&&facing&&attack>.85&&to.length()>1.1){
                bot.guard(null);
                if(choice<.25)bot.pass(to.clone().normalize(),.43,to.length(),null,true);
                else bot.pass(to.clone().normalize(),.50,to.length());
                choice=null;attack=0;return true;
            }
            const ring=bot.basket();
            if(!ring)return true;
            const delta=ring.center.clone().sub(bot.feet).setY(0),distance=delta.length(),dir=delta.normalize();
            const wantsFinish=choice>=.72;
            if(attack>1.0&&wantsFinish&&distance<(choice>.86?1.55:2.55)&&bot.finishAtRim(dir,choice>.86)){
                bot.guard(null);choice=null;attack=0;
            }else if((attack>1.0&&!wantsFinish&&(choice>=.5||attack>3.5)&&distance<4.2)||attack>7){
                startJumpShot(dir);choice=null;attack=0;
            }else{
                const goal=ring.center.clone().setY(0).addScaledVector(dir,-(wantsFinish?1.1:3.1));
                bot.guard(goal,ring.center,spec.speed);
            }
            return true;
        }
        if(!owner.carrying){
            idle=attack=0;
            if(!owner.loose){
                bot.guard(null);looseTime=0;
                // A stopped shot remains playable from either side.
                return true;
            }
            looseTime+=dt;
            const goal=owner.ball.clone().setY(0);
            if(!cooldown&&other.feet.distanceTo(goal)<.595&&(other===human||mode==='full')){
                transfer(owner,other,false);bot.guard(null);return true;
            }
            if(mode==='full'&&looseTime>spec.delay&&!bot.locked&&!bot.recovering){
                bot.guard(goal,goal,spec.speed);
            }else bot.guard(null);
            return mode==='full'||cooldown>0;
        }
        looseTime=0;
        if(owner===bot){
            if(mode==='defense'){
                bot.guard(null);
                if(!cooldown){bot.knock(forward(bot.heading).multiplyScalar(1.7));cooldown=.8;}
                return true;
            }
            const ring=bot.basket();
            if(!ring||bot.locked||bot.recovering){bot.guard(null);return true;}
            attack+=dt;
            const to=ring.center.clone().sub(bot.feet).setY(0);
            const distance=to.length();
            if(attack>spec.delay&&(distance<4.2||attack>4.5)){
                startJumpShot(to.normalize());attack=0;
            }else{
                const goal=ring.center.clone().setY(0).addScaledVector(to.normalize(),-2.8);
                if(human.feet.distanceTo(bot.feet)<1.55)goal.addScaledVector(lateral(bot.heading),2);
                bot.guard(goal,ring.center,spec.speed);
            }
            return true;
        }
        if(human.passFake&&!reacted){
            reacted=true;
            const chance=[.92,.76,.53][level];
            if(Math.random()<chance){
                const dir=lateral(human.heading).multiplyScalar(human.passFake);
                bot.guard(bot.feet.clone().addScaledVector(dir,1.0),human.feet,spec.speed,true);
                cooldown=.58;idle=0;return true;
            }
        }
        if(!human.passFake)reacted=false;
        if(cooldown>0&&reacted)return true;
        const offset=bot.feet.clone().sub(human.feet);
        const distance=offset.length();
        const facing=forward(human.heading);
        const exposed=offset.normalize().dot(facing)>.6;
        if(bot.recovering||bot.locked||cooldown){bot.guard(null);idle=0;return true;}
        const goal=human.feet.clone().addScaledVector(offset,.87);
        if(distance>1.3)goal.addScaledVector(lateral(human.heading),human.side*.24);
        bot.guard(goal,human.feet,spec.speed,true);
        if(human.preparing&&distance<1.38&&level>0&&human.shotTime>.28)bot.block();
        idle=exposed&&distance<1.12&&human.idle&&!human.locked?idle+dt:0;
        if(idle>spec.steal+.1*(human.handling-5)){
            idle=0;bot.guard(null);
            if(mode==='full'&&Math.random()<.5)transfer(human,bot,true);
            else human.knock(lateral(human.heading).multiplyScalar(human.side*3.1).addScaledVector(facing,1.2));
            cooldown=1.1;
        }
        return true;
    }
    return {configure,update,steal,get mode(){return mode;},get level(){return level;},
        get skills(){const value=levels[level].skill;return {mid:value,three:value,freeThrow:value};}};
}
