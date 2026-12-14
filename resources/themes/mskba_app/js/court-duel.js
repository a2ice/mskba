import {randomBotName,normalizeBotName} from './court-photo-captions.js';
import {Vector3,MathUtils} from 'three';
import {catchInReach,dunkLiftFor,maxDunkLift,dunkForward,dunkClearance} from './court-athlete.js';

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
    for(const ring of rings){
        const approach=ring.center.clone().sub(feet).setY(0);
        const distance=approach.length();
        if(distance<1||distance>5)continue;
        approach.normalize();
        if(approach.dot(course)<=.24||approach.dot(dir)<=.63)continue;
        const dunk=length>=48&&distance>=1&&distance<=3&&approach.dot(dir)>.92;
        const inside=ring.scoring?.inside??(ring.center.x<0?1:-1);
        const wing=(feet.z-ring.center.z)*inside;
        const bank=Math.abs(wing)>distance*Math.sin(Math.PI/12)+1e-8;
        return {kind:dunk?2:1,dir:approach,travel:Math.max(0,distance-(dunk?dunkForward:1.24)),
            distance,ring,from:feet.clone(),bank,hand:wing>0?1:-1};
    }
    return null;
}

// Decide once per attack, not every frame as the runner crosses five metres.
function finishDrive(player,plan,dir,distance){
    plan.dunk??=Math.random()<.55;
    return distance<=(plan.dunk?3:4.7)&&distance>.68&&player.finishAtRim(dir,plan.dunk);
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
    {speed:5.15,delay:.30,steal:.85,skill:10},
    {speed:5.15,delay:.18,steal:.42,skill:10,elite:true},
];

// Elite decisions use observable positions, not hidden inputs or guaranteed hits.
const ground=p=>p.clone().setY(0);
const room=(point,rivals)=>Math.min(5,...rivals.map(r=>ground(r.feet).distanceTo(point)));
function laneRoom(from,to,rivals){
    const delta=to.clone().sub(from),length=delta.lengthSq();
    if(length<.01)return 0;
    return Math.min(5,...rivals.map(r=>{
        const offset=ground(r.feet).sub(from);
        const t=MathUtils.clamp(offset.dot(delta)/length,0,1);
        return offset.addScaledVector(delta,-t).length();
    }));
}
function leadPoint(p,time){
    return ground(p.feet).addScaledVector((p.runningVelocity?.clone()??V()).setY(0).clampLength(0,5.15),time);
}
export function eliteAttack(p,ring,rivals,allies=[],skills={}){
    const rim=ground(ring.center),from=ground(p.feet);
    const inside=ring.scoring?.inside??1,arc=ring.scoring?.threePointRadius??6.75;
    const distance=from.distanceTo(rim);
    const shotKind=point=>point.distanceTo(rim)<2?'drive':point.distanceTo(rim)>arc+.18?'three':'mid';
    const value=(point,kind)=>{
        const separation=room(point,rivals),travel=from.distanceTo(point);
        const accuracy=(kind==='three'?skills.three:skills.mid)??10;
        const open=MathUtils.clamp((separation-.75)/1.8,0,1);
        const path=travel>.15?laneRoom(from,point,rivals):separation;
        const expected=(kind==='three'?2:1)*(kind==='drive'?.92:.87)*accuracy/10;
        const crowd=room(point,allies);
        return expected*(.36+.64*open)-.115*travel-.27*Math.max(0,1.0-path)-.12*Math.max(0,1.4-crowd);
    };
    const options=[];
    if(distance>.68&&distance<arc+1.1){
        const kind=shotKind(from);
        options.push({kind,goal:from.clone(),rank:value(from,kind),immediate:true});
    }
    for(const [kind,radius] of [['drive',1.28],['mid',3.65],['three',arc+.62]]){
        for(const angle of [-.84,-.42,0,.42,.84]){
            const point=rim.clone().add(V(inside*radius*Math.cos(angle),0,radius*Math.sin(angle)));
            options.push({kind,goal:point,rank:value(point,kind)});
        }
    }
    return options.sort((a,b)=>b.rank-a.rank)[0];
}
function elitePass(p,allies,rivals,ring){
    const from=ground(p.feet),rim=ground(ring.center),arc=ring.scoring?.threePointRadius??6.75;
    return allies.filter(a=>!a.seated&&!a.spareBall&&!a.locked&&!a.carrying&&!a.jumping).map(a=>{
        const point=leadPoint(a,MathUtils.clamp(a.feet.distanceTo(from)/11,.12,.42));
        const distance=point.distanceTo(from),lane=laneRoom(from,point,rivals);
        const range=point.distanceTo(rim),space=room(point,rivals);
        const rank=space*.55+(range<2.1?.8:range>arc+.15&&range<arc+1?.75:0)+(a.callingPass?.5:0)-distance*.07;
        return {a,point,distance,lane,space,rank};
    }).filter(a=>a.distance>1.3&&a.distance<12&&a.lane>.92&&a.space>1.45).sort((a,b)=>b.rank-a.rank)[0];
}
function eliteGuardGoal(mark,ring,owner){
    const target=leadPoint(mark,mark===owner?.17:.12);
    const toward=ground(ring.center).sub(target).normalize();
    if(mark===owner)return target.addScaledVector(toward,.86);
    // Deny the passing lane without abandoning the assigned player.
    const ballSide=ground(owner.feet).sub(target).normalize();
    return target.addScaledVector(toward,.52).addScaledVector(ballSide,.40);
}
function exposedBall(defender,owner){
    const delta=ground(owner.ball).sub(defender.feet).setY(0);
    return delta.length()<Math.min(defender.reachRadius??1.5,1.18)&&
        delta.clone().normalize().dot(forward(defender.heading))>.10&&!owner.locked;
}

// Estimate an intercept, not the current ball position. Floor restitution
// mirrors the simulation; a rim/wall collision will replan on the next frame.
export function predictIntercept(owner,bot,speed){
    const p=owner.ball.clone(),v=owner.ballVelocity.clone();
    const samples=[];
    for(let i=1;i<=80;i++){
        const dt=1/240,t=i*10*dt;
        for(let j=0;j<10;j++){
            p.addScaledVector(v,dt);p.y-=4.905*dt*dt;v.y-=9.81*dt;
            if(p.y<.12){p.y=.12;v.y=Math.abs(v.y)*.64;if(v.y<.35)v.y=0;v.x*=.975;v.z*=.975;}
            if(p.y<=.125&&!v.y){v.x*=.986;v.z*=.986;}
        }
        const goal=p.clone().setY(0);
        const delta=goal.clone().sub(bot.feet);
        const distance=delta.length();
        if(distance>.01)goal.addScaledVector(delta.normalize(),-.45);
        const reachable=distance<=Math.max(0,t-.10)*speed+.65;
        const catchable=p.y>=.48&&p.y<=bot.height*.88;
        const ground=p.y<.48&&Math.abs(v.y)<2;
        const high=bot.underBasket&&p.y>bot.height*.88&&p.y<=bot.height+ .75&&t>=.24&&t<=.80&&v.y<0&&distance<=.75;
        samples.push({point:p.clone(),goal,time:t,reachable,catchable,ground,high});
        if(reachable&&(catchable||ground||high))return samples.at(-1);
    }
    return samples.find(s=>s.ground&&s.time>1)||samples.at(-1);
}

// A local bot borrows a simulation slot, never a network membership.
export function createDuel(players,request){
    const [human,bot]=players;
    const seats=new Map(), clocks=new Map(), resting=new Set();
    const remoteIds=new Set();
    let teamRim=null,teamArc=null,clearTeam=null,restartTeam=null,lastPossession=null;
    let check=null,opening=null,started=false,teamSize=2;
    const capacity=side=>side==='own'?teamSize-1:teamSize;
    const idsFor=side=>side==='own'?(teamSize===3?[2,5]:[2]):(teamSize===3?[3,4,6]:[3,4]);
    function setTeamSize(size){if(mode==='team'&&(started||opening||seats.size))return false;teamSize=size===3?3:2;request();return true;}
    function randomRoster(){
        if(mode!=='team'||started||opening)return false;
        for(const team of ['own','rival'])while(seats.size<5&&idsFor(team).some(id=>!seats.has(id))){
            const height=172+Math.floor(Math.random()*39);
            const body=['slim','normal','athletic','stocky'][Math.floor(Math.random()*4)];
            const weight=Math.round((height/100)**2*({slim:21,normal:23,athletic:25,stocky:28}[body]+Math.random()*2));
            const level=Math.floor(Math.random()*levels.length);
            const skills=Object.fromEntries(['mid','three','freeThrow','handling','defense','stamina','speed'].map(key=>[key,Math.round(MathUtils.clamp(levels[level].skill+(levels[level].elite?0:(Math.random()-.5)*1.6),1,10)*10)/10]));
            if(!addBot({team,height,weight,body,uniform:team==='own'?'same':'mskba_light',level,skills,number:''}))break;
        }
        return true;
    }
    const numbers=new Map();
    const botNames=new Map();
    function nameFor(id){if(id===1)return 'Игрок';if(!botNames.has(id))botNames.set(id,randomBotName([...botNames.values()]));return botNames.get(id);}
    function setName(id,value){
        if(id<2||id>6)return false;
        const name=normalizeBotName(value)||randomBotName([...botNames].filter(([key])=>key!==id).map(([,n])=>n));
        botNames.set(id,name);if(seats.has(id))seats.get(id).name=name;request();return name;
    }

    function numberFor(id){return numbers.get(id)??setNumber(id,'');}
    function setNumber(id,value){
        const raw=String(value??'').trim();
        if(raw&&!/^\d{1,2}$/.test(raw))return null;
        const used=new Set([...numbers].filter(([key])=>key!==id).map(([,n])=>n));
        const pool=Array.from({length:99},(_,i)=>String(i+1).padStart(2,'0')).filter(n=>!used.has(n));
        const n=raw?String(Number(raw)).padStart(2,'0'):pool[Math.floor(Math.random()*pool.length)];
        if(!n||n==='00'||used.has(n))return null;
        numbers.set(id,n);players[id-1]?.setNumber?.(n);
        if(seats.has(id))seats.get(id).number=n;
        request();return n;
    }
    function startMatch(){
        if(mode!=='team'||started||opening||human.seated||human.spareBall||seats.size!==teamSize*2-1||!teamRim||!teamArc)return false;
        opening={id:human.id,fired:false,turn:0,delay:0};
        request();return true;
    }
    function openingShot(id){if(opening?.id===id)opening.fired=true;}
    function nextOpening(){
        const side=teamOf(players[opening.id-1])==='own'?'rival':'own';
        const candidates=activeTeamPlayers().filter(p=>teamOf(p)===side);
        if(!candidates.length){opening=null;request();return;}
        opening={id:candidates[Math.floor((opening.turn+1)/2)%candidates.length].id,fired:false,turn:opening.turn+1,delay:0};
        request();
    }
    function openingUpdate(dt){
        const owner=sharedOwner(),shooter=players[opening.id-1],bots=activeBots();
        if(!activeTeamPlayers().includes(shooter)){nextOpening();return true;}
        for(const p of bots)if(p!==shooter){p.signalPass?.(false);p.guard(null);}
        if(owner.airborne&&!owner.passing){return true;}
        if(opening.fired){nextOpening();return true;}
        if(owner!==shooter&&owner.carrying){
            // The human may pick up the ball and pass it manually to any
            // teammate/opponent; the turn remains assigned to the shooter.
            if(owner===human||remoteIds.has(owner.id)||owner.locked)return true;
            const delta=shooter.feet.clone().sub(owner.feet).setY(0),distance=delta.length();
            if(distance>.8){
                if(teamOf(owner)==='own'&&distance<7&&Math.random()<.30&&owner.kickOpening?.(delta.clone().normalize(),distance))return true;
                owner.pass(delta.normalize(),.48,distance);
            }else transfer(owner,shooter,false);
            return true;
        }
        if(!shooter.carrying){
            const point=owner.ball.clone().setY(0);
            const canPick=p=>p.canPickGround?.(owner.ball)??p.feet.distanceTo(point)<.595;
            const helper=humanPlayers().find(p=>owner!==p&&canPick(p)&&!p.locked);
            if(owner.loose&&helper){transfer(owner,helper,false);return true;}
            if(owner.loose&&owner!==shooter&&canPick(shooter)&&!shooter.locked){transfer(owner,shooter,false);return true;}
            if(shooter!==human&&!remoteIds.has(shooter.id)){
                let goal=shooter.approachForBall?.(owner.ball)??point;
                if(owner.loose&&owner.recoverGround?.())goal=shooter.approachForBall?.(owner.ball)??owner.ball.clone().setY(0);
                shooter.guard(goal,point,levels[seats.get(shooter.id).level].speed);
            }
            return true;
        }
        if(shooter===human||remoteIds.has(shooter.id))return true;
        const spec=levels[seats.get(shooter.id).level],ring=shooter.basket();
        if(!ring||shooter.locked)return true;
        const goal=V(teamRim.x+teamArc.inside*(teamArc.threePointRadius+.65),0,0);
        if(!outside(shooter)||shooter.feet.distanceTo(goal)>.45){shooter.guard(goal,teamRim,spec.speed);return true;}
        shooter.guard(null);opening.delay+=dt;
        if(opening.delay>.4&&!shooter.jumping)shooter.shoot(ring.center.clone().sub(shooter.feet).setY(0).normalize(),0);
        return true;
    }
    const teamScore={own:0,rival:0},tricks=new Map(),marks=new Map();
    let passCall=null;
    const canRequestPass=()=>mode==='partner'||mode==='team'&&started&&!check&&teamMembers().some(p=>teamOf(p)==='own');
    function requestPass(active,receiver=human){
        if(!active){if(passCall?.id===receiver.id)passCall.held=false;return;}
        const eligible=mode==='partner'&&receiver===human||mode==='team'&&started&&!check&&activeTeamPlayers().some(p=>teamOf(p)===teamOf(receiver)&&p!==receiver);
        if(!eligible||receiver.carrying||passCall?.held)return;
        passCall={id:receiver.id,approved:Math.random()<.75,held:true,delay:.24,ttl:1,used:false};
    }
    function tryLob(passer,aim=null,only=null){
        if(check||mode==='team'&&!started||passer.spareBall||!passer.carrying||passer.locked||!['team','partner'].includes(mode))return false;
        const allies=(only?[only]:[human,...teamMembers()]).filter(p=>p!==passer&&!p.spareBall&&p.callingPass&&!p.carrying&&!p.locked&&!p.jumping&&canShoot(p.id)&&(mode==='partner'||teamOf(p)===teamOf(passer)));
        const candidates=[];
        for(const p of allies){
            const velocity=p.runningVelocity,speed=velocity?.length()??0;
            if(speed<2.35)continue;
            const ring=p.basket(velocity.clone().normalize());if(!ring)continue;
            const to=ring.center.clone().sub(p.feet).setY(0),distance=to.length(),dir=to.normalize();
            if(distance<.85||distance>5.2||dir.dot(velocity.clone().normalize())<.78||dunkLiftFor(ring.center.y,p.height)>maxDunkLift)continue;
            const delay=Math.max(0,(distance-1.65)/speed),time=delay+.50;
            const target=ring.center.clone().addScaledVector(dir,-.14);target.y+=dunkClearance;
            const passDir=target.clone().sub(passer.feet).setY(0),range=passDir.length();
            if(range<1.1||range/time>15||aim&&passDir.normalize().dot(aim)<.60)continue;
            candidates.push({p,plan:{ring,delay,time,target,speed},range});
        }
        candidates.sort((a,b)=>a.range-b.range);
        for(const {p,plan} of candidates)if(passer.lobTo?.(p,plan))return true;
        return false;
    }
    const openings=new Map();
    function openForPass(p,owner,ring,all,dt,spec){
        let state=openings.get(p.id);
        const opponents=mode==='team'?all.filter(a=>teamOf(a)!==teamOf(p)):[];
        const rim=ring.center.clone().setY(0);
        const openAt=point=>opponents.reduce((d,a)=>Math.min(d,a.feet.distanceTo(point)),5);
        const spacingAt=point=>all.filter(a=>a!==p&&a!==owner&&teamOf(a)===teamOf(p)).reduce((d,a)=>Math.min(d,point.distanceTo(openings.get(a.id)?.goal??a.feet)),4);
        if(!state||state.owner!==owner||(state.time-=dt)<=0||state.cut&&p.feet.distanceTo(rim)<1.1){
            const range=ring.scoring?.threePointRadius??6.75,inward=ring.scoring?.inside??1;
            const current=p.feet.distanceTo(rim);
            const cut=current>2.2&&current<6.2&&(spec.elite?laneRoom(ground(p.feet),rim,opponents)>1.1&&room(rim,opponents)>1.55:Math.random()<.48);
            let goal;
            if(cut)goal=rim.clone().addScaledVector(p.feet.clone().sub(rim).normalize(),.65);
            else{
                const candidates=[];
                for(const r of [3.8,range+.40])for(const a of [-.95,-.46,.46,.95]){
                    const point=rim.clone().add(V(inward*r*Math.cos(a),0,r*Math.sin(a)));
                    const separation=point.distanceTo(owner.feet);
                    if(separation<1.8)continue;
                    candidates.push({point,rank:openAt(point)*1.5+spacingAt(point)*.85+Math.min(separation,5)*.24-p.feet.distanceTo(point)*.17+(spec.elite?Math.min(2,laneRoom(ground(owner.feet),point,opponents))*.9:Math.random()*.55)});
                }
                goal=candidates.sort((a,b)=>b.rank-a.rank)[0]?.point??rim.clone().add(V(inward*4,0,0));
            }
            state={owner,cut,goal,time:cut?2.2:spec.elite?.65:1.9+Math.random()*1.7,call:spec.elite||Math.random()<.8};
            openings.set(p.id,state);
        }
        const separation=p.feet.distanceTo(owner.feet);
        const asking=state.call&&separation>1.3&&(state.cut||openAt(p.feet)>1.15);
        p.signalPass?.(asking&&(!spec.elite||laneRoom(ground(owner.feet),ground(p.feet),opponents)>.85));
        p.guard(state.goal,state.cut?ring.center:owner.feet,spec.speed);
    }
    function chooseAttack(){const n=Math.random();return n<.38?'drive':n<.72?'mid':'three';}
    function attackGoal(p,ring,kind){
        const radius=kind==='drive'?1.10:kind==='mid'?3.2+Math.random()*1.3:(ring.scoring?.threePointRadius??6.75)+.70;
        const inward=ring.scoring?.inside??1;
        const to=p.feet.clone().sub(ring.center).setY(0);
        const angle=MathUtils.clamp(Math.atan2(to.z,to.x*inward),-.88,.88);
        return ring.center.clone().setY(0).add(V(inward*radius*Math.cos(angle),0,radius*Math.sin(angle)));
    }
    function requestedPass(p,dt){
        const call=passCall,target=players[(call?.id??1)-1];
        if(target.seated||target.spareBall||!call||!call.approved||call.used||target.carrying||!p.carrying||p.locked||p.jumping||p.performingFeint)return false;
        if(mode==='team'&&teamOf(p)!==teamOf(target))return false;
        p.guard(null);
        call.delay-=dt;
        if(call.delay>0)return true;
        if(tryLob(p,null,target)){call.used=true;return true;}
        const to=target.feet.clone().sub(p.feet).setY(0);
        if(to.length()<.8)return false;
        // Lead a moving receiver a little, but do not change their course or
        // guarantee the catch; opponents may still intercept the actual ball.
        const lead=target.runningVelocity?.clone()??V();
        to.add(lead.multiplyScalar(MathUtils.clamp((to.length()-.42)/11,.12,.48)).clampLength(0,1.55));
        const distance=to.length();
        p.pass(to.normalize(),.55,distance);
        if(!p.carrying){call.used=true;return true;}
        return false;
    }
    function guardMark(p,mark,goal,dt,spec,difficulty){
        let state=marks.get(p.id);
        if(!state||state.mark!==mark){
            state={mark,goal:goal.clone(),sample:0,wait:2+Math.random()*2.5,lapse:0};
            marks.set(p.id,state);
        }
        if(spec.elite){
            // Short but nonzero sampling delay; no artificial defensive freezes.
            state.sample-=dt;
            if(state.sample<=0){state.goal.copy(goal);state.sample=.045;}
            p.guard(state.goal,mark.feet,spec.speed,true);return true;
        }
        state.wait-=dt;state.sample-=dt;
        if(state.lapse>0){
            state.lapse=Math.max(0,state.lapse-dt);
            if(state.lapse>0){
                p.guard(state.goal,mark.feet,spec.speed*.43,true);
                return false;
            }
            state.sample=0;
        }
        if(state.wait<=0){
            state.wait=2.2+Math.random()*3+difficulty*.8;
            state.lapse=[.85,.64,.42,.18][difficulty]+Math.random()*.38;
            p.guard(state.goal,mark.feet,spec.speed*.43,true);
            return false;
        }
        if(state.sample<=0){
            state.goal.copy(goal);
            state.sample=[.34,.23,.14,.065][difficulty]+Math.random()*.08;
        }
        p.guard(state.goal,mark.feet,spec.speed,true);
        return true;
    }
    const outside=p=>{
        if(!teamRim||!teamArc)return true;
        const x=(p.feet.x-teamRim.x)*teamArc.inside;
        return (x>=0?Math.hypot(x,p.feet.z):Math.abs(p.feet.z))>teamArc.threePointRadius+.15;
    };
    const canClaim=id=>mode!=='team'||!resting.has(id)&&!players[id-1]?.seated&&!players[id-1]?.spareBall&&(opening?activeTeamPlayers().some(p=>p.id===id):check?teamOf(players[id-1])===(check.flight?check.receiving:check.scoring):!restartTeam||teamOf(players[id-1])===restartTeam);
    const canShoot=id=>mode!=='team'||!resting.has(id)&&!players[id-1]?.seated&&(opening?id===opening.id&&(opening.fired||outside(players[id-1])):started&&!restartTeam&&clearTeam!==teamOf(players[id-1]));
    const escapes=new Map(),escapeCooldowns=new Map();
    function pressureEscape(p,dt,opponents,spec,ring){
        let state=escapes.get(p.id);
        const cooldown=Math.max(0,(escapeCooldowns.get(p.id)??0)-dt);
        escapeCooldowns.set(p.id,cooldown);
        if(!p.carrying||p.jumping||p.locked){
            escapes.delete(p.id);return false;
        }
        if(state){
            if(p.performingFeint)return true;
            if(state.phase==='feint'){
                // Re-evaluate the exit after the defender has reacted.
                state.goal=escapeGoal(p,opponents,ring,state.sign);
                state.phase='drive';state.time=.64;
            }
            state.time-=dt;
            if(state.time>0&&p.feet.distanceTo(state.goal)>.22){
                p.guard(state.goal,state.goal,spec.speed);
                return true;
            }
            escapes.delete(p.id);
            escapeCooldowns.set(p.id,.55+Math.random()*.55);
            return false;
        }
        if(p.performingFeint)return true;
        const defender=opponents.filter(a=>a.feet.distanceTo(p.feet)<1.50)
            .sort((a,b)=>a.feet.distanceToSquared(p.feet)-b.feet.distanceToSquared(p.feet))[0];
        if(!defender)return false;
        if(cooldown>0)return false;
        const goal=escapeGoal(p,opponents,ring);
        const dir=ground(goal).sub(p.feet).normalize();
        const sign=dir.dot(lateral(p.heading))>=0?1:-1;
        const roll=Math.random();
        const kind=roll<.64?2:roll<.90?3:roll<.96?4:1;
        // First complete the dribble transfer; then accelerate using the
        // regular movement controller and its existing speed/collision cap.
        if(!p.feint(sign*kind))return false;
        p.guard(null);
        escapes.set(p.id,{phase:'feint',goal,sign,time:0});
        return true;
    }
    function escapeGoal(p,opponents,ring,preferred=0){
        const from=ground(p.feet);
        const ahead=ring?ground(ring.center).sub(from).normalize():forward(p.heading);
        const side=V(ahead.z,0,-ahead.x);
        const options=[];
        for(const sign of [-1,1])for(const offset of [1.35,1.9]){
            const goal=from.clone().addScaledVector(side,sign*offset).addScaledVector(ahead,.95);
            const lane=laneRoom(from,goal,opponents),space=room(goal,opponents);
            const rank=lane*1.6+space+(sign===preferred?.12:0);
            options.push({goal,rank});
        }
        return options.sort((a,b)=>b.rank-a.rank)[0].goal;
    }
    function maybeFeint(p,dt,opponents=[],spec=null){
        if(p.performingFeint)return true;
        if(!p.carrying||p.locked||p.jumping)return false;
        // Pressure-triggered moves have their own priority. Here we retain
        // occasional freestyle moves and fake passes away from tight defense.
        if(opponents.some(a=>a.feet.distanceTo(p.feet)<1.50))return false;
        let timer=(tricks.get(p.id)??(1.5+Math.random()*2))-dt;
        if(timer>0){tricks.set(p.id,timer);return false;}
        const defender=opponents.find(a=>a.feet.distanceTo(p.feet)<1.9);
        if(Math.random()<(spec?.elite?(defender ? .93 : 0):(defender ? .82 : .35))){
            const sign=Math.random()<.5?-1:1;
            const n=Math.random(),kind=n<.20?0:n<.40?1:n<.60?2:n<.80?3:4;
            if(kind===0?p.fakePass?.(sign):p.feint(sign*kind)){
                tricks.set(p.id,defender?1.6+Math.random()*1.5:3+Math.random()*4);
                return true;
            }
        }
        tricks.set(p.id,1.3+Math.random()*2);return false;
    }
    let mode=null,level=1,idle=0,cooldown=0,attack=0,looseTime=0,choice=null,reacted=false,jumpShot=null,reboundDelay=0;
    function transfer(from,to,controlled){
        const point=from.ball.clone();
        escapes.delete(from.id);escapes.delete(to.id);escapeCooldowns.delete(from.id);escapeCooldowns.delete(to.id);
        from.park(true);to.take(point,controlled);
        cooldown=.65;idle=attack=looseTime=0;jumpShot=null;
    }
    const teamMembers=()=>mode==='team'?[...seats.keys()].filter(id=>!resting.has(id)).map(id=>players[id-1]):mode?[bot]:[];
    const activeBots=()=>teamMembers().filter(p=>!remoteIds.has(p.id));
    const humanPlayers=()=>[human,...teamMembers().filter(p=>remoteIds.has(p.id))].filter(p=>!p.seated&&!p.spareBall);
    const activeTeamPlayers=()=>[...(!human.seated&&!human.spareBall?[human]:[]),...teamMembers()];
    function setRemotePlayers(ids){
        const next=new Set(ids.filter(id=>mode==='team'&&seats.has(id)&&!resting.has(id)));
        for(const id of new Set([...remoteIds,...next])){
            if(remoteIds.has(id)===next.has(id))continue;
            const p=players[id-1];p.guard(null);p.stop?.();p.signalPass?.(false);
            marks.delete(id);openings.delete(id);escapes.delete(id);escapeCooldowns.delete(id);
            clocks.set(id,{attack:0,cooldown:0});
            if(passCall?.id===id)passCall=null;
        }
        remoteIds.clear();for(const id of next)remoteIds.add(id);
    }
    function restBot(id){
        const p=players[id-1];
        if(mode!=='team'||!seats.has(id)||resting.has(id)||remoteIds.has(id)||!p.parked||p.locked||p.jumping||p.performingFeint)return false;
        resting.add(id);p.signalPass?.(false);p.guard(null);p.stop?.();p.setActor(false);
        marks.delete(id);openings.delete(id);clocks.set(id,{attack:0,cooldown:0});request();return true;
    }
    function resumeBot(id){
        if(!resting.delete(id)||mode!=='team'||!seats.has(id))return false;
        players[id-1].setActor(true);clocks.set(id,{attack:0,cooldown:0});request();return true;
    }
    const teamOf=p=>p===human||seats.get(p.id)?.team==='own'?'own':'rival';
    function sharedOwner(){return [human,...teamMembers(),...players.filter(p=>p.id===7)].find(p=>!p.parked&&!p.spareBall)||human;}
    function addBot(config){
        if(mode!=='team')return false;
        const ids=idsFor(config.team);
        const id=config.id??ids.find(id=>!seats.has(id));
        if(!ids.includes(id)||!players[id-1])return false;
        if(!levels[config.level]||!Number.isFinite(config.height)||!Number.isFinite(config.weight)||config.height<140||config.height>230||config.weight<45||config.weight>180)return false;
        const existing=seats.has(id);
        const number=config.number===undefined?numberFor(id):setNumber(id,config.number);if(!number)return false;
        const name=config.name===undefined?nameFor(id):setName(id,config.name);
        seats.set(id,{...config,id,number,name});clocks.set(id,{attack:0,cooldown:0});
        if(!existing){players[id-1].restore();players[id-1].park(true);}
        request();return true;
    }
    function removeBot(id){
        const p=players[id-1];
        if(!seats.has(id))return;
        if(!p.parked){const target=human.spareBall?players[6]:human;if(target)transfer(p,target,!human.spareBall);}
        p.signalPass?.(false);openings.delete(id);p.guard(null);p.park(true);seats.delete(id);resting.delete(id);clocks.delete(id);marks.delete(id);if(id===2)passCall=null;request();
    }
    function configure(next,difficulty=level){
        if(mode!==next){passCall=null;marks.clear();openings.clear();escapes.clear();escapeCooldowns.clear();for(const p of players)p.signalPass?.(false);}
        if(mode==='team'||next==='team'){
            if(mode===next)return;
            if(mode){
                const owner=sharedOwner();
                if(owner!==human)transfer(owner,human,true);
                for(const p of teamMembers()){p.guard(null);p.park(true);}
            }
            seats.clear();clocks.clear();resting.clear();remoteIds.clear();
            mode=null;const ring=next==='team'?human.basket():null;teamRim=ring?.center.clone()??null;teamArc=ring?.scoring??null;clearTeam=restartTeam=lastPossession=check=opening=null;started=false;tricks.clear();
            teamScore.own=teamScore.rival=0;
            mode=next==='team'?'team':null;
            idle=attack=looseTime=cooldown=0;choice=jumpShot=null;
            if(next&&next!=='team')configure(next,difficulty);
            request();return;
        }
        level=levels[difficulty]?Number(difficulty):1;
        if(next===mode)return;
        bot.guard(null);idle=attack=looseTime=cooldown=0;choice=null;reacted=false;jumpShot=null;reboundDelay=0;
        if(!next){
            if(human.parked)transfer(bot,human,true);
            bot.park(false);
        }else if(!mode){
            bot.restore();bot.park(next!=='partner');
        }else if(next==='partner'){
            if(human.parked)transfer(bot,human,true);
            bot.restore();
        }else if(mode==='partner'){
            bot.park(true);
        }else if(next!=='full'&&human.parked){
            transfer(bot,human,true);
        }
        mode=next;request();
    }
    function steal(actor=human){
        if(mode==='team'){
            if(check||!started)return;
            const owner=sharedOwner();
            if(canClaim(actor.id)&&owner!==actor&&teamOf(owner)!==teamOf(actor)&&owner.carrying&&!owner.locked&&owner.feet.distanceTo(actor.feet)<=actor.reachRadius&&forward(actor.heading).dot(owner.feet.clone().sub(actor.feet).normalize())>.15)transfer(owner,actor,true);
            return;
        }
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
        if(!owner.airborne||bot.carrying||bot.locked||bot.recovering)return false;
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
            if(Math.random()<[.60,.80,.95,.99,.99][level])bot.jump();
            return true;
        }
        const intercept=predictIntercept(owner,bot,spec.speed);
        if(intercept){
            bot.guard(intercept.goal,intercept.point,spec.speed);
            return true;
        }
        return false;
    }
    function checkGoal(p,all){
        const radius=(teamArc?.threePointRadius??6.75)+.48;
        const inward=teamArc?.inside??1;
        const receiving=all.filter(a=>teamOf(a)===check.receiving).sort((a,b)=>a.id-b.id);
        const z=(receiving.indexOf(p)-(receiving.length-1)/2)*Math.min(2.4,radius*.35);
        return V(teamRim.x+inward*Math.sqrt(radius*radius-z*z),0,z);
    }
    function checkReceiver(p){
        return activeTeamPlayers().filter(a=>teamOf(a)===check.receiving&&outside(a))
            .sort((a,b)=>a.feet.distanceToSquared(p.feet)-b.feet.distanceToSquared(p.feet))[0];
    }
    function sendCheck(p){
        if(!check||check.flight||!p.carrying||p.locked||p.jumping||teamOf(p)!==check.scoring)return false;
        const receiver=checkReceiver(p);
        if(!receiver)return false;
        const to=receiver.feet.clone().sub(p.feet).setY(0),distance=to.length();
        if(distance<.65)return false;
        const current=check;
        p.guard(null);
        // Same physical pass as in open play; the check is not a teleport.
        current.flight=true;
        p.pass(to.normalize(),.48,distance);
        if(p.carrying){current.flight=false;return false;}
        return true;
    }
    function checkUpdate(owner,all,bots){
        if(check.flight&&owner.carrying&&teamOf(owner)===check.receiving){
            lastPossession=check.receiving;
            restartTeam=null;clearTeam=outside(owner)?null:check.receiving;
            check=null;request();return false;
        }
        const side=check.flight?check.receiving:check.scoring;
        const eligible=all.filter(p=>teamOf(p)===side);
        const point=owner.ball.clone().setY(0);
        const pickup=eligible.slice().sort((a,b)=>a.feet.distanceToSquared(point)-b.feet.distanceToSquared(point))[0];
        if(!owner.carrying&&owner.loose&&pickup&&pickup!==owner&&!pickup.locked&&(pickup.canPickGround?.(owner.ball)??pickup.feet.distanceTo(point)<.595)){
            transfer(owner,pickup,false);return true;
        }
        for(const p of bots){
            const spec=levels[seats.get(p.id).level],clock=clocks.get(p.id);
            p.signalPass?.(false);clock.attack=0;clock.shot=null;clock.plan=null;clock.cooldown=0;
            if(p.locked||p.jumping)continue;
            if(!check.flight&&teamOf(p)===check.receiving){
                const goal=checkGoal(p,all);
                p.guard(outside(p)?p.feet.clone():goal,owner.carrying?owner.feet:point,spec.speed);
            }else if(!owner.carrying&&p===pickup){
                const plan=owner.airborne?predictIntercept(owner,p,spec.speed):null;
                if(owner.loose)owner.recoverGround?.();p.guard(plan?.goal??p.approachForBall?.(owner.ball)??point,plan?.point??point,spec.speed);
            }else if(owner===p&&owner.carrying&&!check.flight){
                p.guard(null);
                if(sendCheck(p))return true;
            }else p.guard(null);
        }
        return true;
    }
    function teamUpdate(dt){
        if(opening)return openingUpdate(dt);
        if(!started){for(const p of activeBots())p.guard(null);return false;}
        const owner=sharedOwner(),all=activeTeamPlayers();
        const bots=activeBots();
        if(check&&checkUpdate(owner,all,bots))return true;
        if(owner.carrying){
            const side=teamOf(owner);
            if(lastPossession&&lastPossession!==side)clearTeam=side;
            lastPossession=side;
            if(restartTeam===side)restartTeam=null;
            if(clearTeam===side&&outside(owner))clearTeam=null;
        }
        const nearest=(list,p)=>list.reduce((best,a)=>!best||a.feet.distanceToSquared(p.feet)<best.feet.distanceToSquared(p.feet)?a:best,null);
        const pursuit=owner.carrying?null:bots.filter(p=>canClaim(p.id)&&!p.locked&&!p.recovering).map(p=>({p,plan:owner.airborne?predictIntercept(owner,p,levels[seats.get(p.id).level].speed):null}))
            .sort((a,b)=>(a.plan?(a.plan.reachable?0:4)+a.plan.time:a.p.feet.distanceTo(owner.ball))-(b.plan?(b.plan.reachable?0:4)+b.plan.time:b.p.feet.distanceTo(owner.ball)))[0]?.p;
        const helper=humanPlayers().find(p=>canClaim(p.id)&&owner!==p&&!p.locked&&(p.canPickGround?.(owner.ball)??p.feet.distanceTo(owner.ball.clone().setY(0))<.595));
        if(owner.loose&&helper){transfer(owner,helper,false);return true;}
        for(const p of bots){
            const config=seats.get(p.id),spec=levels[config.level],clock=clocks.get(p.id);
            clock.cooldown=Math.max(0,clock.cooldown-dt);
            if(p.locked)continue;
            if(clock.shot){
                if(!p.carrying)clock.shot=null;
                else if(p.lift>=.47||!p.jumping){p.shoot(clock.shot,0);clock.shot=null;}
                continue;
            }
            if(p.jumping)continue;
            if(!owner.carrying){
                escapes.delete(p.id);p.signalPass?.(false);clock.attack=0;clock.plan=null;
                if(p!==pursuit){
                    if(spec.elite&&owner.airborne&&!owner.passing){
                        const ring=p.basket();
                        if(ring){
                            const side=p.id%2?1:-1;
                            const goal=ground(ring.center).add(V((ring.scoring?.inside??1)*1.65,0,side*(1.15+.38*(p.id%3))));
                            p.guard(goal,owner.ball,spec.speed*.82);continue;
                        }
                    }
                    p.guard(null);continue;
                }
                const plan=owner.airborne?predictIntercept(owner,p,spec.speed):null;
                const point=plan?.point??owner.ball;
                if(owner.loose)owner.recoverGround?.();p.guard(plan?.goal??p.approachForBall?.(owner.ball)??point.clone().setY(0),point,spec.speed);
                if(owner.loose&&owner!==p&&(p.canPickGround?.(owner.ball)??p.feet.distanceTo(point.clone().setY(0))<.595)){transfer(owner,p,false);return true;}
                if(p.underBasket&&owner.airborne&&plan?.high&&!clock.cooldown){
                    clock.cooldown=.7;
                    if(Math.random()<[.60,.80,.95,.99,.99][config.level])p.jump();
                }
                continue;
            }
            const ring=p.basket();if(!ring)continue;
            if(owner===p){
                p.signalPass?.(false);openings.delete(p.id);
                if(requestedPass(p,dt)){clock.attack=0;continue;}
                const rivals=all.filter(a=>teamOf(a)!==teamOf(p));
                if(pressureEscape(p,dt,rivals,spec,ring)){clock.plan=null;continue;}
                if(clearTeam===teamOf(p)&&teamArc){
                    const goal=V(teamRim.x+teamArc.inside*(teamArc.threePointRadius+.45),0,0);
                    p.guard(goal,goal,spec.speed);
                    continue;
                }
                const ally=all.filter(a=>a!==p&&teamOf(a)===teamOf(p)).sort((a,b)=>{const rank=q=>(q.callingPass?2:0)+Math.min(4,...rivals.map(r=>r.feet.distanceTo(q.feet)))-.13*q.feet.distanceTo(p.feet);return rank(b)-rank(a);})[0];
                clock.attack+=dt;
                if(!spec.elite&&ally!==human&&ally?.callingPass&&tryLob(p,null,ally)){clock.attack=0;clock.plan=null;continue;}
                if(spec.elite&&clock.attack>spec.delay&&!clock.cooldown){
                    const options=all.filter(a=>a!==p&&teamOf(a)===teamOf(p));
                    const pass=elitePass(p,options,rivals,ring);
                    const space=room(ground(p.feet),rivals);
                    if(pass&&(pass.space>space+.65||space<1.6)&&(!pass.a.callingPass||pass.a!==human)){
                        if(pass.a!==human&&pass.a.callingPass&&tryLob(p,null,pass.a)){clock.attack=0;clock.plan=null;continue;}
                        p.pass(pass.point.clone().sub(p.feet).setY(0).normalize(),.55,pass.distance);
                        if(!p.carrying){clock.attack=0;clock.plan=null;clock.cooldown=.85;continue;}
                    }
                    clock.cooldown=.35;
                }
                if(!spec.elite&&ally&&clock.attack>spec.delay&&clock.cooldown===0){
                    const delta=ally.feet.clone().sub(p.feet),facing=forward(ally.heading).dot(delta.clone().normalize().negate())>.25;
                    if((facing||ally.callingPass)&&delta.length()>1.3&&Math.random()<(ally!==human&&ally.callingPass ? .68 : .25)){
                        p.pass(delta.clone().normalize(),.55,delta.length());clock.attack=0;clock.plan=null;clock.cooldown=1.2;continue;
                    }
                    clock.cooldown=.65;
                }
                clock.replan=Math.max(0,(clock.replan??0)-dt);
                if(spec.elite&&(!clock.plan||!clock.replan)){
                    clock.plan=eliteAttack(p,ring,rivals,all.filter(a=>a!==p&&teamOf(a)===teamOf(p)),config.skills);
                    clock.replan=.42;
                }
                if(!clock.plan){
                    let kind=chooseAttack();
                    if(config.level===3){
                        const range=p.feet.distanceTo(ring.center.clone().setY(0));
                        const space=Math.min(5,...rivals.map(r=>r.feet.distanceTo(p.feet)));
                        if(space>1.8&&range>3&&range<(ring.scoring?.threePointRadius??6.75)+1.2)kind=outside(p)?'three':'mid';
                        else if(range<2.8&&space>1.2)kind='drive';
                    }
                    clock.plan={kind,goal:attackGoal(p,ring,kind)};
                }
                const {kind,goal}=clock.plan;
                const to=ring.center.clone().sub(p.feet).setY(0),distance=to.length(),dir=to.normalize();
                const close=rivals.some(a=>a.feet.distanceTo(p.feet)<1.22);
                if(kind!=='drive'&&close&&clock.attack>.7&&(!clock.cooldown||spec.elite)&&Math.random()<dt*(spec.elite?5:2)&&p.stepBack?.(dir)){
                    clock.attack=0;clock.plan=null;clock.cooldown=1.2;continue;
                }
                if(kind==='drive'&&finishDrive(p,clock.plan,dir,distance)){clock.attack=0;clock.plan=null;continue;}
                if((kind!=='drive'&&p.feet.distanceTo(goal)<.45&&clock.attack>(spec.elite?.28:.55)&&(!spec.elite||room(ground(p.feet),rivals)>1.25))||clock.attack>7){
                    p.guard(null);if(p.jump())clock.shot=dir;else p.shoot(dir,0);
                    clock.attack=0;clock.plan=null;continue;
                }
                if(maybeFeint(p,dt,rivals,spec))continue;
                p.guard(goal,ring.center,spec.speed);
            }else if(teamOf(owner)===teamOf(p)){
                escapes.delete(p.id);clock.attack=0;
                clock.plan=null;openForPass(p,owner,ring,all,dt,spec);
            }else{
                escapes.delete(p.id);p.signalPass?.(false);openings.delete(p.id);clock.attack=0;clock.plan=null;
                const rivals=all.filter(a=>teamOf(a)!==teamOf(p));
                const defenders=all.filter(a=>teamOf(a)===teamOf(p));
                const primary=nearest(defenders,owner);
                const others=defenders.filter(a=>a!==primary).sort((a,b)=>a.id-b.id);
                const targets=rivals.filter(a=>a!==owner).sort((a,b)=>a.id-b.id);
                const mark=p===primary?owner:targets[others.indexOf(p)%Math.max(1,targets.length)]??owner;
                const toward=ring.center.clone().sub(mark.feet).setY(0).normalize();
                if(mark===owner&&owner.passFake&&!clock.fakeSeen){
                    clock.fakeSeen=true;
                    if(Math.random()<[.85,.65,.42,.15,.035][config.level]){
                        p.guard(p.feet.clone().addScaledVector(lateral(owner.heading),owner.passFake*.85),owner.feet,spec.speed,true);
                        clock.cooldown=.5;continue;
                    }
                }
                if(!owner.passFake)clock.fakeSeen=false;
                const attentive=guardMark(p,mark,spec.elite?eliteGuardGoal(mark,ring,owner):mark.feet.clone().addScaledVector(toward,.95),dt,spec,config.level);
                const distance=p.feet.distanceTo(owner.feet);
                if(attentive&&mark===owner&&owner.preparing&&distance<1.4&&!clock.cooldown&&(!spec.elite||owner.shotTime>.19)){p.block();clock.cooldown=1;}
                else if(attentive&&mark===owner&&distance<1.1&&!clock.cooldown&&!owner.locked&&(spec.elite?exposedBall(p,owner):owner.idle)){
                    clock.cooldown=spec.elite?.90:1.1;
                    if(p.reach()&&Math.random()<(spec.elite?.69:.15+config.level*.12)){transfer(owner,p,true);return true;}
                }
            }
        }
        return true;
    }
    function partnerUpdate(dt,spec){
        if(bot.alleyActive)return true;
        cooldown=Math.max(0,cooldown-dt);
        if(jumpShot){
            if(!bot.carrying)jumpShot=null;
            else{
                if(bot.lift>=.47||!bot.jumping){const dir=jumpShot;jumpShot=null;bot.shoot(dir,0);}
                return true;
            }
        }
        if(!bot.carrying){
            choice=null;attack=0;
            const candidates=[human,bot].filter(p=>p.ballAvailable).map(p=>({p,plan:p.airborne?predictIntercept(p,bot,spec.speed):null}));
            candidates.sort((a,b)=>(a.plan?(a.plan.reachable?0:4)+a.plan.time:a.p.ball.distanceTo(bot.feet)/spec.speed)-(b.plan?(b.plan.reachable?0:4)+b.plan.time:b.p.ball.distanceTo(bot.feet)/spec.speed));
            const candidate=candidates[0];
            const ring=bot.basket();
            if(human.carrying&&ring&&(!candidate||candidate.p.ball.distanceTo(bot.feet)>2.0)){
                openForPass(bot,human,ring,[human,bot],dt,spec);return true;
            }
            bot.signalPass?.(false);openings.delete(bot.id);
            if(candidate){
                if(candidate.p.airborne&&pursueRebound(candidate.p,dt,spec))return true;
                const point=candidate.p.ball.clone().setY(0);
                if(candidate.p.loose)candidate.p.recoverGround?.();bot.guard(bot.approachForBall?.(candidate.p.ball)??point,point,spec.speed);
            }else bot.guard(null);
            return true;
        }
        bot.signalPass?.(false);openings.delete(bot.id);
        if(requestedPass(bot,dt)){attack=0;choice=null;return true;}
        if(maybeFeint(bot,dt,[],spec))return true;
            if(bot.locked){bot.guard(null);return true;}
            attack+=dt;
            if(spec.elite){
                const ring=bot.basket();if(!ring)return true;
                const to=ground(ring.center).sub(bot.feet),distance=to.length(),dir=to.normalize();
                if(!choice||typeof choice!=='object'||(choice.replan-=dt)<=0){choice=eliteAttack(bot,ring,[],[human]);choice.replan=.42;}
                if(attack>.28&&choice.kind==='drive'&&finishDrive(bot,choice,dir,distance)){
                    bot.guard(null);choice=null;attack=0;
                }else if((choice.kind!=='drive'&&bot.feet.distanceTo(choice.goal)<.45&&attack>.28)||attack>7){
                    startJumpShot(dir);choice=null;attack=0;
                }else bot.guard(choice.goal,ring.center,spec.speed);
                return true;
            }
            if(choice===null)choice=Math.random();
            const to=human.feet.clone().sub(bot.feet);
            const facing=forward(human.heading).dot(to.clone().normalize().negate())>.35;
            if(choice<.5&&!human.carrying&&facing&&attack>.85&&to.length()>1.1){
                bot.guard(null);
                if(choice<.25)bot.pass(to.clone().normalize(),.43,to.length(),null,true);
                else bot.pass(to.clone().normalize(),.50,to.length());
                choice=null;attack=0;return true;
            }
            const ring=bot.basket();
            if(!ring)return true;
            const delta=ring.center.clone().sub(bot.feet).setY(0),distance=delta.length(),dir=delta.normalize();
            const wantsFinish=choice>=.60;
            const wantsThree=choice>=.30&&choice<.60;
            const range=wantsFinish?1.1:wantsThree?(ring.scoring?.threePointRadius??6.75)+.65:3.8;
            if(attack>.45&&wantsFinish&&distance<=(choice>.73?3:4.7)&&distance>.68&&bot.finishAtRim(dir,choice>.73)){
                bot.guard(null);choice=null;attack=0;
            }else if((!wantsFinish&&attack>.85&&Math.abs(distance-range)<.55)||attack>7){
                startJumpShot(dir);choice=null;attack=0;
            }else{
                const goal=ring.center.clone().setY(0).addScaledVector(dir,-range);
                bot.guard(goal,ring.center,spec.speed);
            }
            return true;
    }
    function update(dt){
        if(!mode)return false;
        if(passCall){
            if(players[passCall.id-1]?.carrying)passCall.used=true;
            if(!passCall.held&&(passCall.ttl-=dt)<=0)passCall=null;
        }
        if(mode==='team')return teamUpdate(dt);
        const spec=levels[level];
        if(mode==='partner')return partnerUpdate(dt,spec);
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
        if(!owner.carrying){
            escapes.delete(bot.id);choice=null;idle=attack=0;
            if(!owner.loose){
                bot.guard(null);looseTime=0;
                // A stopped shot remains playable from either side.
                return true;
            }
            looseTime+=dt;
            const goal=owner.ball.clone().setY(0);
            if(!cooldown&&(other.canPickGround?.(owner.ball)??other.feet.distanceTo(goal)<.595)&&(other===human||mode==='full')){
                transfer(owner,other,false);bot.guard(null);return true;
            }
            if(mode==='full'&&looseTime>spec.delay&&!bot.locked&&!bot.recovering){
                owner.recoverGround?.();bot.guard(bot.approachForBall?.(owner.ball)??goal,goal,spec.speed);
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
            if(pressureEscape(bot,dt,[human],spec,ring)){choice=null;return true;}
            if(maybeFeint(bot,dt,[human],spec))return true;
            attack+=dt;
            const to=ring.center.clone().sub(bot.feet).setY(0);
            const distance=to.length(),dir=to.normalize();
            if(spec.elite&&(!choice||typeof choice!=='object'||(choice.replan-=dt)<=0)){choice=eliteAttack(bot,ring,[human]);choice.replan=.42;}
            if(!choice)choice={kind:chooseAttack()};
            if(!choice.goal)choice.goal=attackGoal(bot,ring,choice.kind);
            if(choice.kind!=='drive'&&human.feet.distanceTo(bot.feet)<1.25&&attack>.7&&Math.random()<dt*(spec.elite?5:2)&&bot.stepBack?.(dir)){attack=0;choice=null;return true;}
            if(choice.kind==='drive'&&finishDrive(bot,choice,dir,distance)){attack=0;choice=null;return true;}
            if((choice.kind!=='drive'&&bot.feet.distanceTo(choice.goal)<.45&&attack>(spec.elite?.28:.55)&&(!spec.elite||room(ground(bot.feet),[human])>1.25))||attack>7){
                startJumpShot(dir);attack=0;choice=null;
            }else bot.guard(choice.goal,ring.center,spec.speed);
            return true;
        }
        escapes.delete(bot.id);
        if(human.passFake&&!reacted){
            reacted=true;
            const chance=[.92,.76,.53,.18,.04][level];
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
        if(!guardMark(bot,human,spec.elite&&bot.basket()?eliteGuardGoal(human,bot.basket(),human):goal,dt,spec,level)){idle=0;return true;}
        if(human.preparing&&distance<1.38&&level>0&&human.shotTime>.28)bot.block();
        idle=(spec.elite?exposedBall(bot,human):exposed&&distance<1.12&&human.idle&&!human.locked)?idle+dt:0;
        if(idle>spec.steal+.1*(human.handling-5)){
            idle=0;bot.guard(null);
            if(!bot.reach())return true;
            if(mode==='full'&&Math.random()<(spec.elite?.72:.5))transfer(human,bot,true);
            else human.knock(lateral(human.heading).multiplyScalar(human.side*3.1).addScaledVector(facing,1.2));
            cooldown=1.1;
        }
        return true;
    }
    return {configure,update,steal,addBot,removeBot,teamOf,activeBots,setRemotePlayers,isRemote:id=>remoteIds.has(id),restBot,resumeBot,isResting:id=>resting.has(id),
        startMatch,openingShot,numberFor,setNumber,nameFor,setName,capacity,setTeamSize,randomRoster,get teamSize(){return teamSize;},get started(){return started;},get opening(){return opening?{id:opening.id,turn:opening.turn}:null;},
        get teamRim(){return teamRim;},get teamScore(){return {...teamScore};},
        sendCheck,get checking(){return !!check;},tryLob,requestPass,get canRequestPass(){return canRequestPass();},canShoot,canClaim,get clearRequired(){return clearTeam;},get restartTeam(){return restartTeam;},
        recordScore(id,earned){
            if(mode==='team'){
                const side=teamOf(players[id-1]);
                if(opening){
                    if(id===opening.id&&earned===3){
                        opening=null;started=true;clearTeam=restartTeam=side;
                        check={scoring:side==='own'?'rival':'own',receiving:side,flight:false};
                        request();
                    }
                    return;
                }
                if(!canShoot(id))return;
                teamScore[side]+=earned===3?2:1;
                clearTeam=restartTeam=side==='own'?'rival':'own';
                check={scoring:side,receiving:restartTeam,flight:false};
            }
        },
        get roster(){return [...seats.values()];},
        isBot(id){return mode==='team'?seats.has(id)&&!remoteIds.has(id):!!mode&&id===2;},
        skillsFor(id){const l=mode==='team'?seats.get(id)?.level:level;const value=levels[l??1].skill;return {mid:value,three:value,freeThrow:value,handling:value,defense:value,stamina:value,speed:value,...(mode==='team'?seats.get(id)?.skills:null)};},
        get mode(){return mode;},get level(){return level;},
        get skills(){const value=levels[level].skill;return {mid:value,three:value,freeThrow:value};}};
}
