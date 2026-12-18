import {scoreAggression} from './court-aggression.js';
import {randomBotBuild,randomBotTone} from './court-outfit.js';
import {practiceDribble,practiceBehindPass} from './court-independent-practice.js';
import {chooseTrainingRim} from './court-gameplay-06a.mjs';
import {randomBotName,normalizeBotName} from './court-photo-captions.js';
import {Vector3,MathUtils} from 'three';
import {longPassStrength,passSpeed} from './court-game-rules.js';
import {alleyRelease} from './court-finishes.js';
import {catchInReach,dunkForward,dunkClearance} from './court-athlete.js';

const V=(...xyz)=>new Vector3(...xyz);
// Body radii are world metres and track the effective rendered build.
export const bodyContactRadius=width=>MathUtils.clamp(.35*(Number(width)||.90),.25,.43);
const pairSpacing=(a,b)=>MathUtils.clamp((a?.collisionRadius??.315)+(b?.collisionRadius??.315),.53,.84);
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
        return to.length()<=5+1e-8&&to.normalize().dot(course)>.24&&to.dot(dir)>.63;
    });
    if(!ring)return null;
    const delta=ring.center.clone().sub(feet).setY(0);
    const along=delta.dot(dir),error=delta.addScaledVector(dir,-along).length();
    const dunk=length>=48&&along>=.9&&along<=3+1e-8&&error<.40;
    // The jumper stops short of the cylinder, facing its centre. Only the
    // hands and ball cross above the rim; the torso remains outside.
    if(dunk){
        const approach=ring.center.clone().sub(feet).setY(0);
        const travel=approach.length()-dunkForward;
        return {kind:2,dir:approach.normalize(),travel,ring,from:feet.clone(),style:along>2?"two-step":"hop"};
    }
    const approach=ring.center.clone().sub(feet).setY(0);
    const bank=approach.clone().normalize().dot(V(-ring.scoring.inside,0,0))<Math.cos(Math.PI/12);
    return {kind:1,dir:approach.clone().normalize(),travel:Math.max(0,approach.length()-1.24),ring,from:feet.clone(),bank};
}

// Movement uses a swept circle so fast players cannot tunnel through another body.
export function createContact(id,athlete,peers,constrain=null,{friendly=()=>false,onBlocked=()=>{}}={}){
    const keepInside=(point,cfg)=>constrain?constrain(point):limit(point,cfg);
    const feet=athlete.feet,shift=V(),delta=V(),seen=new Map();
    let blockedBy=0,touch=0,age=0,quiet=0,notified=false,waiting=0,stagger=0,recover=0,pushId=0,pushSerial=0;
    const self=()=>peers().find(p=>p.id===id);
    function recoil(dir,cfg){
        if(stagger||recover)return false;
        const side=V(dir.z,0,-dir.x);
        const choice=s=>{
            const end=feet.clone().addScaledVector(dir,.12).addScaledVector(side,s*.82);
            keepInside(end,cfg);
            return end.sub(feet);
        };
        const a=choice(1),b=choice(-1);
        shift.copy(a.lengthSq()>=b.lengthSq()?a:b);
        stagger=.52;recover=1.35;return true;
    }
    function tick(dt,cfg,carrying,defending){
        let near=false;recover=Math.max(0,recover-dt);waiting=Math.max(0,waiting-dt);
        const me=self();
        for(const other of peers()){
            if(other.id===id||!other.visible)continue;
            delta.subVectors(other.feet,feet);
            const distance=delta.length(),spacing=pairSpacing(me,other);
            if(carrying&&distance<1.42&&delta.dot(lateral(athlete.heading))*athlete.side<-.13)near=true;
            if(!other.local){
                const [target,serial]=other.impulse;
                const prev=seen.get(other.id);seen.set(other.id,serial);
                if(prev!=null&&serial!==prev&&target===id&&distance<1.35&&!athlete.busy&&!stagger&&me?.ai&&friendly(me,other))
                    recoil(delta.clone().normalize().negate(),cfg);
            }
            // Only correct true overlap, with a small deadband and a bounded
            // velocity. A stationary defender is not pushed away by a moving
            // attacker. Exactly coincident spawns use a deterministic axis.
            if(distance<spacing-.025){
                const move=!!me?.movingIntent,otherMove=!!other.movingIntent;
                const correct=!other.local||move!==otherMove?(!other.local||move):me?.ai!==other.ai?!me?.ai:other.id<id;
                if(correct&&!stagger){
                    const dir=distance>1e-6?delta.clone().divideScalar(distance):V(id<other.id?1:-1,0,0);
                    feet.addScaledVector(dir,-Math.min(spacing-.025-distance,.75*dt));keepInside(feet,cfg);
                }
            }
        }
        if(touch){
            if(blockedBy!==touch){blockedBy=touch;age=0;notified=false;}
            quiet=0;age+=dt;
            const other=peers().find(p=>p.id===blockedBy&&p.visible);
            if(!notified&&other&&age>=.28&&other.feet.distanceTo(feet)<=pairSpacing(me,other)+.18){
                notified=true;
                if(other.ai&&friendly(me,other)&&!other.locked){
                    const dir=other.feet.clone().sub(feet).setY(0).normalize();
                    if(other.local){if(other.yieldTo(dir,cfg))waiting=.22;}
                    else{pushId=other.id;pushSerial=pushSerial%99+1;waiting=.35;}
                }else if(!friendly(me,other))onBlocked(other);
            }
        }else if((quiet+=dt)>.45){blockedBy=age=0;notified=false;}
        touch=0;
        athlete.pressure(near,defending,dt);
        if(stagger>0){
            const fraction=Math.min(1,dt/stagger);
            feet.addScaledVector(shift,fraction);shift.multiplyScalar(1-fraction);
            stagger=Math.max(0,stagger-dt);keepInside(feet,cfg);
        }
    }
    function travel(dir,distance,cfg,notify=false){
        if(stagger||waiting)return 0;
        let hit=null;const me=self();
        for(const other of peers()){
            if(other.id===id||!other.visible)continue;
            const spacing=pairSpacing(me,other);
            delta.subVectors(other.feet,feet);
            const dot=delta.dot(dir),sq=spacing**2-delta.lengthSq()+dot*dot;
            if(dot<=0||sq<0)continue;
            const first=Math.max(0,dot-Math.sqrt(sq));
            if(first>=distance)continue;
            hit=other;distance=first;
        }
        if(hit&&notify)touch=hit.id;
        return distance;
    }
    return {travel,tick,recoil,get waiting(){return waiting>0;},get recovering(){return recover>0;},get stagger(){return stagger>0;},
        get blocker(){return blockedBy;},get impulse(){return [pushId,pushSerial];},
        reset(){blockedBy=touch=age=quiet=waiting=stagger=recover=pushId=pushSerial=0;notified=false;seen.clear();}};
}

const levels=[
    {speed:2.55,delay:1.55,steal:3.1,skill:1},
    {speed:3.65,delay:.95,steal:2.15,skill:4},
    {speed:4.85,delay:.55,steal:1.35,skill:6},
    {speed:5.15,delay:.30,steal:.85,skill:7.5},
    {speed:5.15,delay:.18,steal:.42,skill:9,elite:true},
];

export function guestSkills(level,jump){
    const value=levels[level??3]?.skill??levels[3].skill;
    return {mid:value,three:value,freeThrow:value,handling:value,defense:value,stamina:value,speed:value,jump};
}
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
export function humanPassReady(passer,receiver){
    if(!receiver||receiver.carrying||receiver.locked||receiver.seated||receiver.jumping||receiver.energyResting)return false;
    if(receiver.callingPass)return true;
    const dx=passer.feet.x-receiver.feet.x,dz=passer.feet.z-receiver.feet.z;
    const range=Math.hypot(dx,dz);
    return range>1e-5&&(Math.sin(receiver.heading)*dx+Math.cos(receiver.heading)*dz)/range>.25;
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

// Choose once at each made basket, not every frame.
export function inboundPressure(lead,random=Math.random){
    if(lead>10)return 0;
    if(lead>=5)return lead===5?2:1+Number(random()>=.5);
    return 2+Number(random()>=.5);
}
export function breakawayPass(p,allies,rivals,ring,bounds){
    if(!ring||!bounds)return null;
    const from=ground(p.feet),rim=ground(ring.center),attack=Math.sign(rim.x)||1;
    return allies.filter(a=>a!==p&&!a.seated&&!a.spareBall&&!a.energyResting&&!a.locked&&!a.carrying&&!a.jumping).map(a=>{
        const progress=attack*(a.feet.x-from.x),range=a.feet.distanceTo(from);
        const speed=longPassStrength(range),time=.65+range/passSpeed(speed);
        const point=leadPoint(a,MathUtils.clamp(time,.7,1.8));
        point.x=MathUtils.clamp(point.x,-bounds.L/2+.7,bounds.L/2-.7);point.z=MathUtils.clamp(point.z,-bounds.W/2+.7,bounds.W/2-.7);
        const distance=point.distanceTo(from),space=room(point,rivals),lane=laneRoom(from,point,rivals);
        const ahead=rivals.filter(r=>attack*(r.feet.x-a.feet.x)>1&&Math.abs(r.feet.z-a.feet.z)<3).length;
        return {a,point,distance,progress,space,lane,ahead,rank:progress*.25+space-lane*.0+lane*.28-ahead*1.35+(a.callingPass?.5:0)};
    }).filter(a=>a.progress>7&&a.distance>9&&a.space>1.8&&a.lane>.85&&a.ahead<=1).sort((a,b)=>b.rank-a.rank)[0]??null;
}
// A local bot borrows a simulation slot, never a network membership.
export function aggressionChance(value,deficit=0){
    const level=MathUtils.clamp(Math.round(Number(value)||3),1,10);
    return level===1?(deficit>10?.02:0):(level-1)/30;
}
export function createDuel(players,request){
    const [human,bot]=players;
    const seats=new Map(), clocks=new Map(), resting=new Set(),practiceBreaks=new Map(),approaches=new Map();
    const remoteIds=new Set();
    let teamRim=null,teamArc=null,clearTeam=null,restartTeam=null,lastPossession=null;
    let check=null,opening=null,inbound=null,started=false,teamSize=2,training=false,paused=false,timeout=null,timeoutCooldown=0;
    const randomTeamName=()=>['Соколы','Титаны','Волки','Гром','Орлы','Кометы','Феникс','Молния','Беркуты','Вихрь'][Math.floor(Math.random()*10)];
    const teamNames={own:randomTeamName(),rival:randomTeamName()};
    if(teamNames.rival===teamNames.own)teamNames.rival=teamNames.own==='Гром'?'Вихрь':'Гром';
    function setTeamName(side,value){
        if(!['own','rival'].includes(side))return false;
        const name=String(value??'').trim().replace(/\s+/g,' ').slice(0,40);
        if(!name)return false;
        teamNames[side]=name;request();return true;
    }
    const timeoutRunning=()=>!!timeout&&!timeout.pending;
    function finishMatch(){
        if(mode!=='team'||!started&&!opening&&!training)return false;
        timeout=null;timeoutCooldown=0;
        training=paused=started=false;opening=inbound=check=restartTeam=clearTeam=lastPossession=null;
        teamScore.own=teamScore.rival=0;
        passCall=null;marks.clear();openings.clear();escapes.clear();escapeCooldowns.clear();approaches.clear();practiceBreaks.clear();
        for(const p of [human,...teamMembers()]){
            p.setHuddle?.(null);p.interruptWarmup?.();p.stop?.();p.guard(null);p.signalPass?.(false);
            if(clocks.has(p.id))clocks.set(p.id,{attack:0,cooldown:0});
        }
        request();return true;
    }
    function requestTimeout(side='own'){
        if(mode!=='team'||!started||training||paused||timeout||!['own','rival'].includes(side))return false;
        if(![human,...teamMembers()].some(p=>teamOf(p)===side&&!p.seated))return false;
        timeout={side,pending:true,remaining:60,wait:0,elapsed:0,signature:'',leader:null,goals:new Map()};
        request();return true;
    }
    function endTimeout(){
        timeout=null;timeoutCooldown=120;
        // A huddle may have moved the assigned inbounder away from the
        // baseline. Re-enter the positioning phase with the same possession.
        if(inbound&&inbound.phase!=='flight'){inbound.phase='retrieve';inbound.time=0;inbound.readyTime=0;}
        for(const p of [human,...teamMembers()]){p.setHuddle?.(null);p.guard(null);p.stop?.();}
        request();
    }
    function updateTimeout(dt){
        const t=timeout;if(!t)return false;
        const all=[human,...teamMembers()].filter(p=>p.visible&&!p.seated&&!p.arriving);
        if(t.pending){
            t.wait+=dt;
            // Do not annul a basket from a shot already in motion.
            if(t.wait<8&&players.some(p=>!p.parked&&!p.spareBall&&(p.airborne||p.preparing||p.longPassPending)))return true;
            t.pending=false;
            for(const p of all)p.prepareHuddle?.();
        }
        t.remaining=Math.max(0,t.remaining-dt);t.elapsed+=dt;
        if(t.remaining<=0){endTimeout();return true;}
        const members=all.filter(p=>teamOf(p)===t.side).sort((a,b)=>a.id-b.id);
        const signature=members.map(p=>p.id).join(',');
        if(t.signature!==signature||!t.leader){
            t.signature=signature;t.goals.clear();
            const lead=members.find(p=>p.ai&&!p.energyResting&&!p.carrying)??members.find(p=>p.ai)??members[0];
            t.leader=lead?.id??null;
            const bounds=human.courtBounds??{L:28,W:15};
            const attack=lead?targetRim(lead):teamRim;
            const radius=Math.min(2.6,Math.max(1.15,members.length*.32));
            const sign=Math.sign(attack?.x??1)||1;
            const center=V(fullCourt()?-sign*Math.max(radius+.45,bounds.L*.25):MathUtils.clamp((teamRim?.x??0)*.24,-bounds.L*.24,bounds.L*.24),0,
                MathUtils.clamp((t.side==='own'?1:-1)*bounds.W*.22,-bounds.W/2+radius+.5,bounds.W/2-radius-.5));
            t.center=center;
            if(lead)t.goals.set(lead.id,center);
            const others=members.filter(p=>p!==lead);
            others.forEach((p,i)=>{
                const angle=others.length===1?Math.PI/2:Math.PI*2*i/others.length;
                t.goals.set(p.id,center.clone().add(V(Math.cos(angle)*radius,0,Math.sin(angle)*radius)));
            });
        }
        const leader=members.find(p=>p.id===t.leader),listeners=members.filter(p=>p!==leader);
        const turn=Math.floor(t.elapsed/3.2),phase=(t.elapsed%3.2)/3.2;
        const listener=listeners[turn%Math.max(1,listeners.length)];
        for(const p of all){
            const goal=t.goals.get(p.id);
            const speaking=p===leader&&!!listener;
            const look=speaking?listener.feet:leader?.feet;
            const gesture=speaking?Math.max(0,Math.sin(Math.PI*Math.min(1,phase*1.6)))*.85:0;
            p.setHuddle?.({goal:goal??null,look:goal?look??null:null,talk:speaking?1:0,gesture,side:turn%2?1:-1});
        }
        return true;
    }
    const capacity=side=>side==='own'?teamSize-1:teamSize;
    const idsFor=side=>[...(side==='own'?[2,5,8,10,12,14,16,3,4,6,9,11,13,15,17]:[3,4,6,9,11,13,15,17,2,5,8,10,12,14,16])].filter(id=>players[id-1]);
    function setTeamSize(size){
        if(started||opening)return false;
        const next=Number(size);if(![1,2,3,5].includes(next)||next===5&&human.baskets?.length!==2)return false;
        teamSize=next;request();return true;
    }
    function startTraining(){
        if(mode!=='team'||started||opening||!seats.size)return false;
        if(training)return true;
        training=true;practiceBreaks.clear();clearTeam=restartTeam=check=inbound=null;request();return true;
    }
    function stopTraining(){training=false;practiceBreaks.clear();for(const p of teamMembers()){p.interruptWarmup?.();p.guard(null);}request();}
    function randomRoster(excluded=[]){
        if(mode!=='team'||started||opening)return false;
        for(const team of ['own','rival'])while([...seats.values()].filter(c=>c.team===team).length<capacity(team)&&seats.size<15&&idsFor(team).some(id=>!seats.has(id))){
            const {height,body,weight}=randomBotBuild('male',true);
            const level=Math.floor(Math.random()*levels.length);
            const skills=Object.fromEntries(['mid','three','freeThrow','handling','defense','stamina','speed'].map(key=>[key,levels[level].skill]));
            const pick=list=>list[Math.floor(Math.random()*list.length)];
            if(!addBot({team,height,weight,body,uniform:team==='own'?'same':'mskba_light',level,skills,number:'',
                skin_tone:randomBotTone(),hair_color:pick(['black','dark_brown','brown','blond','ginger']),hairstyle:pick(['male_bald','male_buzz','male_short','male_curls']),facial_hair:pick(['none','short_beard','goatee','mustache'])},excluded))break;
        }
        return true;
    }
    const numbers=new Map();
    const botNames=new Map(),botNameGenders=new Map(),generatedNames=new Set();
    function nameFor(id,gender=null){
        if(id===1)return 'Игрок';
        gender=gender??botNameGenders.get(id)??seats.get(id)?.appearance?.gender??seats.get(id)?.gender??'male';
        if(!botNames.has(id)||generatedNames.has(id)&&botNameGenders.get(id)!==gender){
            botNames.set(id,randomBotName([...botNames].filter(([key])=>key!==id).map(([,n])=>n),gender));
            generatedNames.add(id);
        }
        botNameGenders.set(id,gender);return botNames.get(id);
    }
    function setName(id,value,gender=null,explicit=false){
        if(id<2||id===7||id>17||!players[id-1])return false;
        gender=gender??botNameGenders.get(id)??seats.get(id)?.appearance?.gender??seats.get(id)?.gender??'male';
        const raw=normalizeBotName(value),wasGenerated=generatedNames.has(id)&&raw===botNames.get(id)&&!explicit;
        const regenerate=!raw||wasGenerated&&botNameGenders.get(id)!==gender;
        const name=regenerate?randomBotName([...botNames].filter(([key])=>key!==id).map(([,n])=>n),gender):raw;
        if(regenerate||wasGenerated)generatedNames.add(id);else generatedNames.delete(id);
        botNameGenders.set(id,gender);botNames.set(id,name);if(seats.has(id))seats.get(id).name=name;request();return name;
    }

    function numberFor(id){return (seats.get(id)?.virtualMember?seats.get(id).number:null)??players[id-1]?.fixedNumber??numbers.get(id)??setNumber(id,'');}
    function setNumber(id,value){
        const actor=players[id-1];if(actor?.fixedNumber!=null)return actor.fixedNumber;if(actor?.numberLocked)return null;
        const raw=String(value??'').trim();
        if(raw&&!/^\d{1,2}$/.test(raw))return null;
        const used=new Set([...numbers].filter(([key])=>key!==id).map(([key,n])=>players[key-1]?.fixedNumber??n));
        for(const p of players)if(p.id!==id&&p.fixedNumber!=null)used.add(p.fixedNumber);
        const pool=Array.from({length:99},(_,i)=>String(i+1).padStart(2,'0')).filter(n=>!used.has(n));
        const n=raw?String(Number(raw)).padStart(2,'0'):pool[Math.floor(Math.random()*pool.length)];
        if(!n||n==='00'||used.has(n))return null;
        numbers.set(id,n);players[id-1]?.setNumber?.(n);
        if(seats.has(id))seats.get(id).number=n;
        request();return n;
    }
    const fullCourt=()=>teamSize===5;
    const targetRim=p=>{
        if(training||mode!=='team')return null;
        if(!fullCourt()||!started||teamOf(p)==='own')return teamRim;
        return human.baskets?.find(r=>r.center.distanceToSquared(teamRim)>.01)?.center??teamRim;
    };
    function startMatch(){
        if(mode!=='team'||started||opening||human.seated||human.spareBall||teamMembers().length!==teamSize*2-1||[...seats.values()].filter(c=>c.team==='own'&&!resting.has(c.id)).length!==teamSize-1||!teamRim||!teamArc||teamMembers().some(p=>p.arriving))return false;
        if(fullCourt()&&human.baskets?.length!==2)return false;
        training=false;paused=false;inbound=null;timeout=null;timeoutCooldown=0;
        opening={id:human.id,fired:false,turn:0,delay:0};
        request();return true;
    }
    function openingShot(id){if(opening?.id===id)opening.fired=true;}
    function nextOpening(){
        const side=teamOf(players[opening.id-1])==='own'?'rival':'own';
        const candidates=activeTeamPlayers().filter(p=>teamOf(p)===side);
        if(!candidates.length){
            const remaining=[human,...teamMembers()].find(p=>teamOf(p)===side);
            if(remaining){opening={id:remaining.id,fired:false,turn:opening.turn+1,delay:0};}
            else{opening=null;started=true;restartTeam=clearTeam=check=inbound=null;}
            request();return;
        }
        opening={id:candidates[Math.floor((opening.turn+1)/2)%candidates.length].id,fired:false,turn:opening.turn+1,delay:0};
        request();
    }
    function openingUpdate(dt){
        const owner=sharedOwner(),shooter=players[opening.id-1],bots=activeBots();
        if(shooter===human&&human.spareBall){
            // The reserve is not part of the opening contest. The human can
            // shoot it freely without consuming the primary-ball turn.
            for(const p of bots){p.signalPass?.(false);p.guard(null);}
            return true;
        }
        if(!activeTeamPlayers().includes(shooter)){nextOpening();return true;}
        for(const p of bots)if(p!==shooter){p.signalPass?.(false);p.guard(null);}
        if(owner.airborne&&!owner.passing){return true;}
        if(opening.fired){nextOpening();return true;}
        if(owner!==shooter&&owner.carrying){
            // The human may pick up the ball and pass it manually to any
            // teammate/opponent; the turn remains assigned to the shooter.
            if(owner===human||remoteIds.has(owner.id)||owner.locked||!readyForPass(owner,shooter))return true;
            const delta=shooter.feet.clone().sub(owner.feet).setY(0),distance=delta.length();
            if(distance>.8){
                if(teamOf(owner)==='own'&&distance<7&&Math.random()<.30&&owner.kickOpening?.(delta.clone().normalize(),distance))return true;
                passTo(owner,shooter,delta.normalize(),.48,distance);
            }else transfer(owner,shooter,false);
            return true;
        }
        if(!shooter.carrying){
            const point=owner.ball.clone().setY(0);
            const canPick=p=>p.canPickGround?.(owner.ball)??p.feet.distanceTo(point)<.595;
            const helper=humanPlayers().find(p=>owner!==p&&canPick(p)&&!p.locked&&!p.carrying);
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
    const humanReceiver=p=>p===human||remoteIds.has(p.id);
    const readyForPass=(from,to)=>!!to&&to.visible!==false&&!to.seated&&!to.leaving&&!to.arriving&&!resting.has(to.id)&&(!humanReceiver(to)||humanPassReady(from,to));
    const passTo=(from,to,dir,strength,distance,elevation=null,bounce=false)=>{
        if(!readyForPass(from,to))return false;
        return from.pass(dir,strength,distance,elevation,bounce,false,null,()=>readyForPass(from,to));
    };
    const canRequestPass=()=>mode==='partner'||mode==='team'&&(started||training||opening)&&
        (teamMembers().some(p=>teamOf(p)==='own')||opening?.id===human.id||check?.receiving==='own');
    function requestPass(active,receiver=human){
        if(!active){if(passCall?.id===receiver.id)passCall.held=false;return;}
        const restart=opening?.id===receiver.id||check?.receiving===teamOf(receiver);
        const eligible=mode==='partner'&&receiver===human||mode==='team'&&(started||training||opening)&&(restart||activeTeamPlayers().some(p=>teamOf(p)===teamOf(receiver)&&p!==receiver));
        if(!eligible||receiver.carrying||passCall?.held)return;
        passCall={id:receiver.id,approved:restart||!!inbound||Math.random()<.75,held:true,delay:.24,ttl:1,used:false};
    }
    function tryLob(passer,aim=null,only=null){
        if(check||mode==='team'&&!started&&!training||passer.spareBall&&!training||!passer.carrying||passer.locked||!['team','partner'].includes(mode))return false;
        const allies=(only?[only]:[human,...teamMembers()]).filter(p=>p!==passer&&(!passer.ai||readyForPass(passer,p))&&!p.spareBall&&(mode==='partner'||p.parked)&&!trainingIdle(p.id)&&p.callingPass&&!p.carrying&&!p.locked&&!p.jumping&&canShoot(p.id)&&(mode==='partner'||teamOf(p)===teamOf(passer)));
        const candidates=[];
        for(const p of allies){
            const velocity=p.runningVelocity,speed=velocity?.length()??0;
            if(speed<2.35)continue;
            const ring=p.basket(velocity.clone().normalize());if(!ring)continue;
            const to=ring.center.clone().sub(p.feet).setY(0),distance=to.length(),dir=to.normalize();
            if(distance<.85||distance>5.2||dir.dot(velocity.clone().normalize())<.78||p.dunkTier(ring.center.y)<3)continue;
            const delay=Math.max(0,(distance-1.65)/speed),time=delay+alleyRelease(ring.center.y,p.height)-.07;
            const target=ring.center.clone().addScaledVector(dir,-.14);target.y+=dunkClearance+.04;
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
        const angle=MathUtils.clamp(Math.atan2(ring.scoring?.sideHoop?to.x:to.z,(ring.scoring?.sideHoop?to.z:to.x)*inward),-.88,.88);
        const longitudinal=inward*radius*Math.cos(angle),lateral=radius*Math.sin(angle);
        return ring.center.clone().setY(0).add(ring.scoring?.sideHoop?V(lateral,0,longitudinal):V(longitudinal,0,lateral));
    }
    function requestedPass(p,dt){
        const call=passCall,target=players[(call?.id??1)-1];
        if(target.seated||target.spareBall||!call||!call.approved||call.used||!readyForPass(p,target)||target.carrying||!p.carrying||p.locked||p.jumping||p.performingFeint)return false;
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
        if(passTo(p,target,to.normalize(),fullCourt()&&distance>10?longPassStrength(distance):.55,distance)){call.used=true;return true;}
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
    const canClaim=id=>{
        if(mode!=='team')return true;
        const p=players[id-1];
        if(!p||paused||timeoutRunning()||!activeTeamPlayers().includes(p)||p.arriving||p.seated||p.spareBall||p.energyResting||resting.has(id)||!(id===1||started||training||opening))return false;
        if(inbound)return inbound.phase==='flight'?!p.behindBaseline:id===inbound.id;
        return opening?true:check?teamOf(p)===(check.flight?check.receiving:check.scoring):!restartTeam||teamOf(p)===restartTeam;
    };
    const canShoot=id=>mode!=='team'||!paused&&!timeoutRunning()&&!inbound&&!players[id-1]?.arriving&&!resting.has(id)&&!players[id-1]?.seated&&(training|| (opening?id===opening.id&&(opening.fired||outside(players[id-1])):started&&!restartTeam&&(fullCourt()||clearTeam!==teamOf(players[id-1]))));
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
        if(from.handoffBall){
            if(!to.parked){
                if(to.carrying||!to.exchangeSpare?.(from))return false;
                to.take(point,controlled);
            }else if(!from.handoffBall(to,controlled))return false;
        }else{from.park(true);to.take(point,controlled);}
        cooldown=.65;idle=attack=looseTime=0;jumpShot=null;return true;
    }
    const teamMembers=()=>mode==='team'?[...seats.keys()].filter(id=>!resting.has(id)).map(id=>players[id-1]):mode?[bot]:[];
    const activeBots=()=>teamMembers().filter(p=>!remoteIds.has(p.id));
    const humanPlayers=()=>[human,...teamMembers().filter(p=>remoteIds.has(p.id))].filter(p=>!p.seated&&!p.spareBall);
    const activeTeamPlayers=()=>[...(!human.seated&&(!human.spareBall||training)?[human]:[]),...teamMembers().filter(p=>!p.arriving&&(training||!p.spareBall))];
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
    const teamOf=p=>training||p===human||seats.get(p.id)?.team==='own'?'own':'rival';
    function sharedOwner(){return [human,...teamMembers(),...players.filter(p=>p.id===7)].find(p=>!p.parked&&!p.spareBall)||human;}
    function addBot(config,excluded=[],preserveActor=false){
        if(mode!=='team')return false;
        const ids=idsFor(config.team);
        const id=config.id??ids.find(id=>!seats.has(id)&&!excluded.includes(id));
        if(!ids.includes(id)||!players[id-1]||(!seats.has(id)&&(seats.size>=15||excluded.includes(id))))return false;
        if(!levels[config.level]||!Number.isFinite(config.height)||!Number.isFinite(config.weight)||config.height<(config.virtualMember?100:140)||config.height>(config.virtualMember?250:230)||config.weight<(config.virtualMember?25:45)||config.weight>(config.virtualMember?250:180))return false;
        const existing=seats.has(id);
        const number=config.virtualMember&&/^\d{2}$/.test(String(config.number))?config.number:config.number===undefined?numberFor(id):setNumber(id,config.number);if(!number)return false;if(config.virtualMember)numbers.set(id,number);
        const gender=config.appearance?.gender??config.gender??'male';
        const name=config.name===undefined?nameFor(id,gender):setName(id,config.name,gender,!!config.virtualMember);
        seats.set(id,{...config,aggression:MathUtils.clamp(Math.round(Number(config.aggression??seats.get(id)?.aggression??3)),1,10),id,number,name});clocks.set(id,{attack:0,cooldown:0});
        if(!existing&&!training&&!preserveActor){players[id-1].restore();players[id-1].park(true);}
        request();return true;
    }
    function reconcileShortRoster(removed=null){
        if(mode!=='team'||training||!started&&!opening)return;
        // These are roster counts, not momentary ball ownership or energy.
        const onCourt=[human,...teamMembers()];
        const count=side=>onCourt.filter(p=>teamOf(p)===side).length;
        if(!count('own')||!count('rival')){
            if(opening){opening=null;started=true;}
            check=inbound=restartTeam=clearTeam=null;
            lastPossession=null;
            return;
        }
        if(opening&&removed===opening.id){
            const side=seats.get(removed)?.team??'rival';
            const next=onCourt.find(p=>p.id!==removed&&teamOf(p)===side)??human;
            opening={id:next.id,fired:false,turn:opening.turn,delay:0};
        }
        if(inbound){
            // No teammate to receive the inbound: permit the remaining
            // player to recover the main ball and resume open play.
            if(count(inbound.team)<2){restartTeam=inbound.team;inbound=null;clearTeam=null;}
            else if(inbound.id===removed){inbound.id=0;inbound.phase='retrieve';inbound.time=0;inbound.readyTime=0;}
        }
    }
    function removeBot(id){
        const p=players[id-1];
        if(!seats.has(id))return false;
        if(!p.parked){
            // A departing actor must not take either physical ball off court.
            // Prefer a neutral slot so a player already holding the other
            // ball does not lose it. Leave the departing ball at its location.
            const target=[players[6],human,...teamMembers()].find(a=>a&&a!==p&&a.parked);
            if(!target)return false;
            if(p.dropBallTo){if(!p.dropBallTo(target))return false;}
            else if(!transfer(p,target,false))return false;
        }
        if(opening?.id===id){
            const side=teamOf(p),next=[human,...teamMembers()].find(a=>a!==p&&teamOf(a)===side);
            if(next)opening={id:next.id,fired:false,turn:opening.turn,delay:0};
        }
        p.signalPass?.(false);openings.delete(id);p.guard(null);p.park(true);p.setSpare?.(false);
        seats.delete(id);resting.delete(id);clocks.delete(id);marks.delete(id);approaches.delete(id);practiceBreaks.delete(id);
        if(passCall?.id===id)passCall=null;
        reconcileShortRoster(id);request();return true;
    }
    function configure(next,difficulty=level){
        if(mode!==next){if(timeout)endTimeout();timeoutCooldown=0;approaches.clear();practiceBreaks.clear();passCall=null;marks.clear();openings.clear();escapes.clear();escapeCooldowns.clear();for(const p of players)p.signalPass?.(false);}
        if(mode==='team'||next==='team'){
            if(mode===next)return;
            if(mode){
                const owner=sharedOwner();
                if(owner!==human)transfer(owner,human,true);
                for(const p of teamMembers()){p.guard(null);p.park(true);}
            }
            seats.clear();clocks.clear();resting.clear();remoteIds.clear();
            mode=null;training=false;paused=false;const ring=next==='team'?human.basket(null,true):null;teamRim=ring?.center.clone()??null;teamArc=ring?.scoring??null;clearTeam=restartTeam=lastPossession=check=opening=inbound=null;started=false;tricks.clear();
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
            if(training){
                if(actor.carrying||!actor.parked||actor.locked)return;
                const target=activeTeamPlayers().filter(p=>p!==actor&&p.carrying&&!p.locked&&!p.jumping&&p.feet.distanceTo(actor.feet)<=actor.reachRadius&&forward(actor.heading).dot(p.feet.clone().sub(actor.feet).normalize())>.15).sort((a,b)=>a.feet.distanceToSquared(actor.feet)-b.feet.distanceToSquared(actor.feet))[0];
                if(target)transfer(target,actor,true);
                return;
            }
            if(check||inbound||!started)return;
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
        if(bot.jumpForThree(dir))jumpShot=dir.clone();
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
        return activeTeamPlayers().filter(a=>teamOf(a)===check.receiving&&outside(a)&&(!p.ai||readyForPass(p,a)))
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
        if(p.ai)passTo(p,receiver,to.normalize(),.48,distance);else p.pass(to.normalize(),.48,distance);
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
    function trainingIdle(id){return training&&(practiceBreaks.get(id)?.remaining??0)>0;}
    function practiceBreak(p,dt){
        let state=practiceBreaks.get(p.id);
        if(!state){state={threshold:30+Math.random()*20,remaining:0,cooldown:0};practiceBreaks.set(p.id,state);}
        if(state.remaining>0){
            state.remaining=Math.max(0,state.remaining-dt);
            if(!state.remaining){state.cooldown=10+Math.random()*12;state.threshold=30+Math.random()*20;p.interruptWarmup?.();}
        }else state.cooldown=Math.max(0,state.cooldown-dt);
        if(p.energyResting)return true; // Mandatory rest is controlled by the player's 10→50 energy rule.
        if(!state.remaining&&!state.cooldown&&p.energy<=state.threshold&&p.energy>10&&!p.carrying&&!p.locked&&!p.jumping&&Math.random()<dt*.55){
            state.remaining=6+Math.random()*10;p.stop?.();p.guard(null);p.signalPass?.(false);
        }
        if(state.remaining>0){
            if(p.carrying){state.remaining=0;state.cooldown=10;p.interruptWarmup?.();return false;}
            p.guard(null);p.signalPass?.(false);return true;
        }
        return false;
    }
    function groupTraining(dt){
        const all=activeTeamPlayers().filter(p=>!p.arriving&&!p.seated),bots=activeBots().filter(p=>all.includes(p));
        const active=bots.filter(p=>!practiceBreak(p,dt)&&!p.energyResting);
        const sources=players.filter(p=>p.sceneVisible&&!p.parked&&!p.benchHolding&&(p.carrying||p.loose||p.airborne));
        const carriers=sources.filter(p=>p.carrying&&all.includes(p));
        const loose=sources.filter(p=>!p.carrying);
        // Each physical ball gets its own pursuer; no double assignment.
        const pursuits=new Map(),assigned=new Set();
        for(const owner of loose){
            const best=active.filter(p=>!assigned.has(p.id)&&!p.carrying&&!p.locked&&!p.jumping&&!p.alleyActive&&(p.parked||p===owner)).map(p=>{
                const spec=levels[seats.get(p.id).level],plan=owner.airborne?predictIntercept(owner,p,spec.speed):null;
                return {p,plan,cost:plan?(plan.reachable?0:4)+plan.time:p.feet.distanceTo(owner.ball)/spec.speed};
            }).sort((a,b)=>a.cost-b.cost)[0];
            if(best){pursuits.set(best.p.id,{owner,plan:best.plan});assigned.add(best.p.id);}
        }
        const defenders=new Map();
        for(const owner of carriers){
            const eligible=active.filter(p=>p!==owner&&!assigned.has(p.id)&&!p.carrying&&p.parked&&!p.locked&&!p.alleyActive).sort((a,b)=>a.feet.distanceToSquared(owner.feet)-b.feet.distanceToSquared(owner.feet));
            const candidate=eligible[0];if(!candidate)continue;
            const clock=clocks.get(candidate.id);
            clock.defendTime=Math.max(0,(clock.defendTime??0)-dt);
            if(!clock.defendTime&&Math.random()<dt*.13)clock.defendTime=2+Math.random()*3;
            if(clock.defendTime>0){defenders.set(candidate.id,owner);assigned.add(candidate.id);}
        }
        for(const p of active){
            const config=seats.get(p.id),spec=levels[config.level],clock=clocks.get(p.id),ring=p.carrying?chooseTrainingRim(p.feet,p.trainingBaskets,{previous:clock.practicePlan?.ring})??p.basket():p.basket();
            clock.cooldown=Math.max(0,(clock.cooldown??0)-dt);
            if(p.locked||p.jumping||p.alleyActive||p.performingFeint||!ring)continue;
            if(p.carrying){
                p.signalPass?.(false);openings.delete(p.id);
                if(requestedPass(p,dt)){clock.attack=0;clock.practicePlan=null;continue;}
                const delta=ground(ring.center).sub(p.feet),range=delta.length();
                clock.attack+=dt;
                if(!clock.practicePlan){
                    clock.practicePlan={pass:Math.random()<.58,wait:.55+Math.random()*1.25,shot:chooseAttack(),ring};
                    if(!p.clearNet?.()&&practiceDribble(p))continue;
                }
                const plan=clock.practicePlan;
                if(p.clearNet?.()){clock.attack=0;clock.practicePlan=null;continue;}
                if(plan.pass&&!all.some(a=>a!==p&&a.parked&&readyForPass(p,a)&&!a.locked&&!a.energyResting&&!trainingIdle(a.id)))plan.pass=false;
                if(plan.pass&&clock.attack>=plan.wait){
                    const receivers=all.filter(a=>a!==p&&readyForPass(p,a)&&a.parked&&!a.carrying&&!a.locked&&!a.jumping&&!a.energyResting&&!trainingIdle(a.id)&&!defenders.has(a.id)&&!pursuits.has(a.id)).map(a=>{
                        const dir=leadPoint(a,.36).sub(p.feet).setY(0),distance=dir.length();
                        return {a,dir,distance,rank:(a.callingPass?2:0)+(a!==human?1.1:0)-distance*.08+Math.random()*.85};
                    }).filter(a=>a.distance>1.3&&a.distance<20).sort((a,b)=>b.rank-a.rank);
                    if(practiceBehindPass(p,receivers.map(target=>target.a))){
                        clock.attack=0;clock.practicePlan=null;continue;
                    }
                    for(const target of receivers){
                        // Use the existing physical alley-oop if the receiver is cutting to the hoop.
                        if(target.a.callingPass&&tryLob(p,null,target.a)){clock.attack=0;clock.practicePlan=null;break;}
                        const strength=target.distance>10?longPassStrength(target.distance):MathUtils.clamp((target.distance/1.05-5.5)/10,.35,.69);
                        if(passTo(p,target.a,target.dir.normalize(),strength,target.distance)){clock.attack=0;clock.practicePlan=null;break;}
                    }
                    if(!clock.practicePlan)continue;
                    plan.pass=false;plan.goal=null;
                }
                if(!plan.pass&&range<=6&&range>=3&&clock.attack>.22&&p.finishAtRim(delta.clone().normalize(),Math.random()<.55)){clock.attack=0;clock.practicePlan=null;continue;}
                if(clock.attack>3.5){p.guard(null);p.shoot(delta.normalize(),0);clock.attack=0;clock.practicePlan=null;continue;}
                const goal=plan.pass?ground(ring.center).addScaledVector(delta.clone().normalize(),-Math.min(5,Math.max(3,range))):attackGoal(p,ring,plan.shot);
                if(!plan.goal)plan.goal=goal;
                p.guard(plan.goal,ring.center,spec.speed*.88);
                continue;
            }
            clock.attack=0;clock.practicePlan=null;
            const pursuit=pursuits.get(p.id),mark=defenders.get(p.id);
            if(pursuit){
                const {owner,plan}=pursuit;
                p.signalPass?.(false);openings.delete(p.id);
                if(owner.loose&&owner!==p&&p.parked&&p.canPickGround?.(owner.ball)){if(transfer(owner,p,false))continue;}
                if(owner.loose)owner.recoverGround?.();
                p.guard(plan?.goal??p.approachForBall?.(owner.ball)??ground(owner.ball),plan?.point??owner.ball,spec.speed);
            }else if(mark){
                p.signalPass?.(false);openings.delete(p.id);
                const offset=p.feet.clone().sub(mark.feet).setY(0),distance=offset.length();
                if(distance<.01)offset.set(1,0,0);else offset.normalize();
                p.guard(ground(mark.feet).addScaledVector(offset,.96),mark.feet,spec.speed*.9,true);
                if(!clock.cooldown&&mark.preparing&&distance<1.38){p.block();clock.cooldown=1.5;}
                else if(!clock.cooldown&&!mark.locked&&distance<=p.reachRadius&&forward(p.heading).dot(mark.feet.clone().sub(p.feet).normalize())>.15&&Math.random()<dt*.7){
                    if(p.reach()){
                        if(Math.random()<.55)transfer(mark,p,true);else mark.knock(offset.clone().multiplyScalar(-2.2));
                        clock.cooldown=1.8;
                    }
                }
            }else{
                const owner=carriers.filter(a=>a!==p).sort((a,b)=>a.feet.distanceToSquared(p.feet)-b.feet.distanceToSquared(p.feet))[0];
                if(owner&&p.parked)openForPass(p,owner,ring,all,dt,spec);
                else{p.signalPass?.(false);p.guard(null);}
            }
        }
        return true;
    }
    function beginInbound(scoring,ring){
        const receiving=scoring==='own'?'rival':'own';
        const rim=human.baskets?.[ring]?.center??targetRim(players.find(p=>teamOf(p)===scoring));
        if(!rim)return;
        const lead=teamScore[scoring]-teamScore[receiving];
        inbound={team:receiving,scoring,rim:rim.clone(),id:0,phase:'retrieve',time:0,readyTime:0,pressure:inboundPressure(lead),pressers:new Set(),goals:new Map()};
        const eligible=activeTeamPlayers().filter(p=>teamOf(p)===scoring&&p!==human&&!remoteIds.has(p.id));
        eligible.sort((a,b)=>a.feet.distanceToSquared(rim)-b.feet.distanceToSquared(rim));
        inbound.pressers=new Set(eligible.slice(0,inbound.pressure).map(p=>p.id));
        for(const p of activeTeamPlayers()){p.signalPass?.(false);p.guard(null);p.stop?.();}
        marks.clear();openings.clear();request();
    }
    function mayPass(p){
        return !timeoutRunning()&&(!inbound||inbound.phase==='flight'||inbound.id===p.id&&inbound.phase==='ready'&&p.behindBaseline);
    }
    function passReleased(p){
        if(!inbound||inbound.id!==p.id||inbound.phase!=='ready')return;
        inbound.phase='flight';inbound.time=0;restartTeam=null;request();
    }
    function inboundUpdate(owner,all,bots,dt){
        const state=inbound;
        state.time+=dt;
        if(state.phase==='flight'){
            if(owner.carrying||owner.loose){
                inbound=null;restartTeam=null;clearTeam=null;
                if(owner.carrying)lastPossession=teamOf(owner);
                request();return false;
            }
            // Let the normal pursuit/interception logic handle the live pass.
            return false;
        }
        const receivers=all.filter(p=>teamOf(p)===state.team&&!p.energyResting&&!p.spareBall&&!p.leaving&&!p.fallen&&!p.seated);
        const defenders=all.filter(p=>teamOf(p)===state.scoring);
        let thrower=receivers.find(p=>p.id===state.id);
        if(thrower&&owner===thrower&&owner.carrying&&state.phase==='retrieve'&&(!state.spot||!thrower.inboundSpot?.(state.rim))){state.spot=thrower.inboundSpot?.(state.rim);}
        if(!thrower||!state.spot){
            thrower=null;
            const candidates=receivers.filter(p=>!p.locked||p===owner&&owner.carrying).sort((a,b)=>
                Number(b===owner&&b.carrying)-Number(a===owner&&a.carrying)+Number(a.id===state.skipThrower)-Number(b.id===state.skipThrower)+
                Number(a===human||remoteIds.has(a.id))-Number(b===human||remoteIds.has(b.id))+
                .001*(a.feet.distanceToSquared(state.rim)-b.feet.distanceToSquared(state.rim)));
            for(const p of candidates){
                state.id=p.id;state.spot=p.inboundSpot?.(state.rim);
                if(state.spot){thrower=p;break;}
            }
            if(!thrower){state.id=0;return true;}
            state.phase='retrieve';state.time=0;state.goals.clear();state.progress=null;request();
        }
        // A live primary ball can become loose again when the thrower is hit.
        if(state.phase!=='retrieve'&&(!owner.carrying||owner!==thrower)&&!thrower.longPassPending){state.phase='retrieve';state.time=0;state.readyTime=0;state.progress=null;}
        const progress={phase:state.phase,owner:owner.id,thrower:thrower.id,point:owner.ball.clone(),feet:thrower.feet.clone()};
        const old=state.progress;
        if(!old||old.phase!==progress.phase||old.owner!==progress.owner||old.thrower!==progress.thrower||old.point.distanceToSquared(progress.point)>.09||old.feet.distanceToSquared(progress.feet)>.09){state.progress=progress;state.stalled=0;}
        else state.stalled=(state.stalled??0)+dt;
        if(state.stalled>3.5){
            state.goals.clear();state.stalled=0;
            if(state.phase==='position')state.spot=thrower.inboundSpot?.(state.rim)??state.spot;
            if(state.phase==='retrieve'&&owner!==thrower&&!owner.carrying){state.skipThrower=thrower.id;state.id=0;state.progress=null;thrower.guard(null);request();return true;}
        }
        const bounds=human.courtBounds??{L:28,W:15},sign=Math.sign(state.rim.x)||1,attack=-sign;
        const teammates=receivers.filter(p=>p!==thrower);
        const runner=teammates.filter(p=>p!==human&&!remoteIds.has(p.id)).sort((a,b)=>attack*(b.feet.x-a.feet.x)||b.energy-a.energy)[0];
        const pressers=defenders.filter(p=>state.pressers.has(p.id));
        const clampPoint=p=>{p.x=MathUtils.clamp(p.x,-bounds.L/2+.85,bounds.L/2-.85);p.z=MathUtils.clamp(p.z,-bounds.W/2+.85,bounds.W/2-.85);return p;};
        if(owner===thrower&&owner.carrying&&state.phase==='retrieve'){
            state.phase='position';state.time=0;request();
        }
        if(state.phase==='position'&&thrower.behindBaseline&&thrower.feet.distanceTo(state.spot)<.48){
            thrower.guard(null);thrower.stop?.();state.phase='ready';state.readyTime=0;request();
        }
        if(state.phase==='ready')state.readyTime+=dt;
        for(const p of bots){
            const config=seats.get(p.id),spec=levels[config.level],clock=clocks.get(p.id);
            clock.attack=0;clock.plan=clock.shot=null;clock.cooldown=0;
            if(p===thrower){
                if(p.locked||p.jumping)continue;
                if(state.phase==='retrieve'){
                    const point=ground(owner.ball);
                    if(owner.loose&&owner!==p&&p.canPickGround?.(owner.ball)){transfer(owner,p,false);continue;}
                    if(owner.loose)owner.recoverGround?.();
                    const plan=owner.airborne?predictIntercept(owner,p,spec.speed):null;
                    p.guard(plan?.goal??p.approachForBall?.(owner.ball)??point,plan?.point??point,spec.speed);
                }else if(state.phase==='position')p.guard(state.spot,state.rim,spec.speed*.70);
                else p.guard(null);
                continue;
            }
            if(p.locked||p.jumping)continue;
            if(teamOf(p)===state.team){
                const i=teammates.indexOf(p);
                let goal;
                if(p===runner){
                    goal=V(attack*(bounds.L/2-3.1),0,(i%2?1:-1)*Math.min(3,bounds.W*.26));
                }else{
                    const saved=state.goals.get(p.id);
                    if(saved&&saved.until>state.time)goal=saved.point;
                    else{
                        const candidates=[];
                        for(const depth of [2.4,4.7,7.0])for(const z of [-.38,-.16,.16,.38]){
                            const point=clampPoint(V(sign*(bounds.L/2-depth),0,bounds.W*z));
                            const space=room(point,defenders),separation=Math.min(5,...teammates.filter(a=>a!==p).map(a=>point.distanceTo(state.goals.get(a.id)?.point??a.feet)));
                            const lane=laneRoom(ground(state.spot),point,defenders);
                            candidates.push({point,rank:space*1.5+separation*.75+lane*.45-p.feet.distanceTo(point)*.13+Math.random()*.35});
                        }
                        goal=candidates.sort((a,b)=>b.rank-a.rank)[0].point;
                        state.goals.set(p.id,{point:goal,until:state.time+.65+Math.random()*.65});
                    }
                }
                const distance=p.feet.distanceTo(thrower.feet);
                p.signalPass?.(distance>1.25&&room(p.feet,defenders)>1.05);
                p.guard(goal,thrower.feet,spec.speed);
            }else{
                p.signalPass?.(false);
                const i=pressers.indexOf(p);
                if(i>=0&&teammates.length){
                    const mark=teammates.slice().sort((a,b)=>a.feet.distanceToSquared(state.spot)-b.feet.distanceToSquared(state.spot))[i%teammates.length];
                    const deny=ground(state.spot).sub(mark.feet).normalize();
                    p.guard(clampPoint(ground(mark.feet).addScaledVector(deny,.85)),thrower.feet,spec.speed*.94,true);
                }else{
                    const n=defenders.filter(a=>!state.pressers.has(a.id)).indexOf(p);
                    const goal=V(attack*(bounds.L*.20+(n%2)*2.1),0,(n-1.5)*Math.min(2.4,bounds.W*.15));
                    p.guard(clampPoint(goal),thrower.feet,spec.speed*(state.pressure===0?.73:.94),false);
                }
            }
        }
        if(state.phase==='ready'&&thrower.ai&&thrower.carrying&&!thrower.locked&&!thrower.jumping&&state.readyTime>.35){
            const ring=thrower.basket();
            const deep=breakawayPass(thrower,teammates.filter(p=>readyForPass(thrower,p)),defenders,ring,bounds);
            const short=teammates.filter(p=>readyForPass(thrower,p)&&!p.locked&&!p.carrying&&!p.jumping&&!p.behindBaseline).map(p=>{
                const distance=p.feet.distanceTo(thrower.feet),lead=leadPoint(p,MathUtils.clamp(distance/11,.12,.65)),point=clampPoint(lead);
                const lane=laneRoom(ground(thrower.feet),point,defenders),space=room(point,defenders);
                return {a:p,point,distance:point.distanceTo(thrower.feet),space,lane,rank:space+lane*.8-distance*.065+(p.callingPass?.55:0)};
            }).filter(p=>p.distance>.85&&p.distance<(state.readyTime>6?23:13)&&(state.readyTime>3||p.lane>.85&&p.space>1.1)).sort((a,b)=>b.rank-a.rank)[0];
            const chosen=deep??short;
            if(chosen){
                const delta=chosen.point.clone().sub(thrower.feet).setY(0),distance=delta.length();
                const strength=deep||distance>10?longPassStrength(distance):MathUtils.clamp((distance/1.05-5.5)/10,.35,.69);
                passTo(thrower,chosen.a,delta.normalize(),strength,distance);
            }
        }
        return true;
    }
    function teamUpdate(dt){
        if(paused)return true;
        if(training)return groupTraining(dt);
        reconcileShortRoster();
        if(opening)return openingUpdate(dt);
        if(!started){for(const p of activeBots())p.guard(null);return false;}
        const owner=sharedOwner(),all=activeTeamPlayers();
        const bots=activeBots();
        if(inbound&&inboundUpdate(owner,all,bots,dt))return true;
        if(check&&checkUpdate(owner,all,bots))return true;
        for(const p of bots){
            const config=seats.get(p.id);
            if(config?.level<3)continue;
            const side=teamOf(p),lead=teamScore[side]-teamScore[side==='own'?'rival':'own'];
            const target=lead>=6?100:lead>=5?75:50;
            if(p.energy<=28&&!p.carrying&&!p.locked&&!p.jumping)p.restEnergy(target);
            else if(p.energyResting)p.restEnergy(target);
        }
        if(owner.carrying){
            const side=teamOf(owner);
            if(!fullCourt()&&lastPossession&&lastPossession!==side)clearTeam=side;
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
            if(config.level>=3&&p.energy<40&&p.carrying&&!p.jumping){
                const ring=p.basket(),range=ring?p.feet.distanceTo(ground(ring.center)):Infinity;
                const ally=all.filter(a=>a!==p&&readyForPass(p,a)&&teamOf(a)===teamOf(p)&&!a.energyResting&&!a.locked).sort((a,b)=>a.feet.distanceToSquared(p.feet)-b.feet.distanceToSquared(p.feet))[0];
                if(ally&&range>3){const delta=ally.feet.clone().sub(p.feet).setY(0);if(delta.length()>1){if(passTo(p,ally,delta.clone().normalize(),.55,delta.length())){p.guard(null);continue;}}}
            }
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
            const ring=fullCourt()&&teamOf(owner)!==teamOf(p)?owner.basket():p.basket();if(!ring)continue;
            if(owner===p){
                p.signalPass?.(false);openings.delete(p.id);
                const rivals=all.filter(a=>teamOf(a)!==teamOf(p));
                if(fullCourt()&&!clock.cooldown){
                    const deep=breakawayPass(p,all.filter(a=>teamOf(a)===teamOf(p)&&readyForPass(p,a)),rivals,ring,human.courtBounds);
                    if(deep){
                        const delta=deep.point.clone().sub(p.feet).setY(0),distance=delta.length();
                        if(passTo(p,deep.a,delta.normalize(),longPassStrength(distance),distance)){
                            clock.attack=0;clock.plan=null;clock.cooldown=1.2;continue;
                        }
                    }
                }
                if(requestedPass(p,dt)){clock.attack=0;continue;}
                if(pressureEscape(p,dt,rivals,spec,ring)){clock.plan=null;continue;}
                if(clearTeam===teamOf(p)&&teamArc){
                    const goal=V(teamRim.x+teamArc.inside*(teamArc.threePointRadius+.45),0,0);
                    p.guard(goal,goal,spec.speed);
                    continue;
                }
                const ally=all.filter(a=>a!==p&&readyForPass(p,a)&&teamOf(a)===teamOf(p)).sort((a,b)=>{const rank=q=>(q.callingPass?2:0)+Math.min(4,...rivals.map(r=>r.feet.distanceTo(q.feet)))-.13*q.feet.distanceTo(p.feet);return rank(b)-rank(a);})[0];
                clock.attack+=dt;
                if(!spec.elite&&ally!==human&&ally?.callingPass&&tryLob(p,null,ally)){clock.attack=0;clock.plan=null;continue;}
                if(spec.elite&&clock.attack>spec.delay&&!clock.cooldown){
                    const options=all.filter(a=>a!==p&&readyForPass(p,a)&&teamOf(a)===teamOf(p));
                    const pass=elitePass(p,options,rivals,ring);
                    const space=room(ground(p.feet),rivals);
                    if(pass&&(pass.space>space+.65||space<1.6)&&(!pass.a.callingPass||pass.a!==human)){
                        if(pass.a!==human&&pass.a.callingPass&&tryLob(p,null,pass.a)){clock.attack=0;clock.plan=null;continue;}
                        passTo(p,pass.a,pass.point.clone().sub(p.feet).setY(0).normalize(),.55,pass.distance);
                        if(!p.carrying){clock.attack=0;clock.plan=null;clock.cooldown=.85;continue;}
                    }
                    clock.cooldown=.35;
                }
                if(!spec.elite&&ally&&clock.attack>spec.delay&&clock.cooldown===0){
                    const delta=ally.feet.clone().sub(p.feet),facing=forward(ally.heading).dot(delta.clone().normalize().negate())>.25;
                    if((facing||ally.callingPass)&&delta.length()>1.3&&Math.random()<(ally!==human&&ally.callingPass ? .68 : .25)){
                        passTo(p,ally,delta.clone().normalize(),.55,delta.length());clock.attack=0;clock.plan=null;clock.cooldown=1.2;continue;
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
                if(kind==='drive'&&distance<=6&&distance>=3&&p.finishAtRim(dir,distance<=3&&Math.random()<.70)){clock.attack=0;clock.plan=null;continue;}
                if((kind!=='drive'&&p.feet.distanceTo(goal)<.45&&clock.attack>(spec.elite?.28:.55)&&(!spec.elite||room(ground(p.feet),rivals)>1.25))||clock.attack>7){
                    p.guard(null);if(p.jumpForThree(dir))clock.shot=dir;else p.shoot(dir,0);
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
        if(bot.clearNet?.()){attack=0;choice=null;return true;}
        if(requestedPass(bot,dt)){attack=0;choice=null;return true;}
        if(maybeFeint(bot,dt,[],spec))return true;
            if(bot.locked){bot.guard(null);return true;}
            attack+=dt;
            if(spec.elite){
                const ring=bot.basket();if(!ring)return true;
                const to=ground(ring.center).sub(bot.feet),distance=to.length(),dir=to.normalize();
                if(!choice||typeof choice!=='object'||(choice.replan-=dt)<=0){choice=eliteAttack(bot,ring,[],[human]);choice.replan=.42;}
                if(attack>.28&&choice.kind==='drive'&&distance<=6&&distance>=3&&bot.finishAtRim(dir,true)){
                    bot.guard(null);choice=null;attack=0;
                }else if((choice.kind!=='drive'&&bot.feet.distanceTo(choice.goal)<.45&&attack>.28)||attack>7){
                    startJumpShot(dir);choice=null;attack=0;
                }else bot.guard(choice.goal,ring.center,spec.speed);
                return true;
            }
            if(choice===null)choice=Math.random();
            if(choice<.5&&(human.seated||human.visible===false))choice=.65;
            const to=human.feet.clone().sub(bot.feet);
            if(choice<.5&&readyForPass(bot,human)&&attack>.85&&to.length()>1.1){
                bot.guard(null);
                if(practiceBehindPass(bot,[human])){choice=null;attack=0;return true;}
                if(choice<.25)passTo(bot,human,to.clone().normalize(),.43,to.length(),null,true);
                else passTo(bot,human,to.clone().normalize(),.50,to.length());
                choice=null;attack=0;return true;
            }
            const ring=bot.basket();
            if(!ring)return true;
            const delta=ring.center.clone().sub(bot.feet).setY(0),distance=delta.length(),dir=delta.normalize();
            const wantsFinish=choice>=.60;
            const wantsThree=choice>=.30&&choice<.60;
            const range=wantsFinish?1.1:wantsThree?(ring.scoring?.threePointRadius??6.75)+.65:3.8;
            if(attack>.45&&wantsFinish&&distance<=6&&distance>=3&&bot.finishAtRim(dir,choice>.73)){
                bot.guard(null);choice=null;attack=0;
            }else if((!wantsFinish&&attack>.85&&Math.abs(distance-range)<.55)||attack>7){
                startJumpShot(dir);choice=null;attack=0;
            }else{
                const goal=ring.center.clone().setY(0).addScaledVector(dir,-range);
                bot.guard(goal,ring.center,spec.speed);
            }
            return true;
    }
    function friendlyContact(a,b){
        if(!a||!b)return false;
        return mode==='partner'||mode==='team'&&teamOf(a)===teamOf(b);
    }
    const aggressionFor=p=>p.aggression??MathUtils.clamp(Math.round(Number(seats.get(p.id)?.aggression??3)||3),1,10);
    function aggressionState(p){
        let state=approaches.get(p.id);
        if(!state){state={near:new Set(),cooldown:0};approaches.set(p.id,state);}
        return state;
    }
    function tickAggression(dt){
        for(const [id,state] of approaches){
            const p=players[id-1];
            if(!p?.visible){approaches.delete(id);continue;}
            state.cooldown=Math.max(0,state.cooldown-dt);
            for(const otherId of state.near){
                const a=players[otherId-1];
                if(!a?.visible||p.feet.distanceTo(a.feet)>1.65)state.near.delete(otherId);
            }
        }
    }
    function attemptAggression(p,a,contact=false){
        if(!p?.ai||!p.visible||!a?.visible||p===a||a.seated||a.fallen||a.leaving||p.leaving||friendlyContact(p,a)||p.locked||p.carrying||p.jumping||p.energy<20||p.reacting)return false;
        const delta=a.feet.clone().sub(p.feet).setY(0),distance=delta.length();
        if(distance>1.17||distance<.001||Math.abs((p.lift??0)-(a.lift??0))>1.25)return false;
        const state=aggressionState(p),aggression=aggressionFor(p);
        if(state.cooldown||state.near.has(a.id))return false;
        const match=mode==='team'?started&&!training&&!paused:mode==='full'||mode==='defense';
        if(contact&&aggression===1){state.near.add(a.id);return false;}
        if(!match&&!contact)return false;
        state.near.add(a.id);
        const side=teamOf(p),deficit=mode==='team'?teamScore[side==='own'?'rival':'own']-teamScore[side]:0;
        const chance=match?aggressionChance(aggression,deficit):.12+.025*aggression;
        if(Math.random()>=chance)return false;
        // Outside a match only a light, single-hand push. In a match the
        // upper aggression levels can produce a full two-handed knockdown.
        const n=(Math.min(10,aggression)-1)/9;
        const force=match?.13+.61*n+Math.random()*(.17+.09*n):.13+Math.random()*.22;
        if(!p.beginShove?.(delta.normalize(),force))return false;
        state.cooldown=3+Math.random()*3;return true;
    }
    function contactResponse(mover,blocker){
        if(!mode||mode==='partner'||timeout||opening||check||inbound||friendlyContact(mover,blocker))return false;
        // A bot who encounters a screen may wait or push. A human pressing
        // into a stationary opponent can also provoke that opponent.
        return (mover.ai&&attemptAggression(mover,blocker,true))||(!mover.ai&&blocker.ai&&attemptAggression(blocker,mover,true));
    }
    function initiativeShoves(dt){
        tickAggression(dt);
        for(const p of activeBots()){const side=teamOf(p);const bonus=mode==='team'&&started&&!training&&!paused?scoreAggression(teamScore[side],teamScore[side==='own'?'rival':'own'],fullCourt()?'basketball':'streetball'):mode==='full'?scoreAggression(p.individualScore??0,human.individualScore??0,'streetball'):0;p.configureAggression?.(seats.get(p.id)?.aggression??3,bonus);}
        if(!mode||mode==='partner'||training||paused||opening||check||inbound||mode==='team'&&!started)return false;
        let active=false;
        for(const p of activeBots()){
            if(!p.visible)continue;
            const rivals=players.filter(a=>a!==p&&a.visible&&!a.seated&&!a.fallen&&!friendlyContact(p,a));
            for(const a of rivals)if(attemptAggression(p,a,false)){active=true;break;}
        }
        return active;
    }
    function update(dt){
        if(!mode)return false;
        if(timeout)return updateTimeout(dt);
        timeoutCooldown=Math.max(0,timeoutCooldown-dt);
        if(mode==='team'&&started&&!paused&&!training&&!timeoutCooldown&&teamScore.own-teamScore.rival>=5&&activeBots().some(p=>teamOf(p)==='rival')&&Math.random()<dt*.018){
            requestTimeout('rival');return updateTimeout(dt);
        }
        initiativeShoves(dt);
        if(passCall){
            if(players[passCall.id-1]?.carrying)passCall.used=true;
            if(!passCall.held&&(passCall.ttl-=dt)<=0)passCall=null;
        }
        if(mode==='team')return teamUpdate(dt);
        const spec=levels[level];
        if(mode==='partner')return partnerUpdate(dt,spec);
        cooldown=Math.max(0,cooldown-dt);
        const owner=[human,bot,players[6]].find(p=>p&&!p.parked&&!p.spareBall)??human;
        const other=owner===human?bot:owner===bot?human:bot;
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
            if(!cooldown&&!other.carrying&&(other.canPickGround?.(owner.ball)??other.feet.distanceTo(goal)<.595)&&(other===human||mode==='full')){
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
            if(choice.kind==='drive'&&distance<=6&&distance>=3&&bot.finishAtRim(dir,Math.random()<.70)){attack=0;choice=null;return true;}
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
    return {configure,update,steal,addBot,removeBot,teamOf,activeBots,friendlyContact,contactResponse,setRemotePlayers,isRemote:id=>remoteIds.has(id),restBot,resumeBot,isResting:id=>resting.has(id),
        startMatch,finishMatch,requestTimeout,timeoutRunning,setTeamName,get teamNames(){return {...teamNames};},get timeout(){return timeout?{side:timeout.side,pending:timeout.pending,remaining:timeout.remaining,name:teamNames[timeout.side]}:null;},startTraining,stopTraining,get training(){return training;},trainingIdle,openingShot,numberFor,setNumber,nameFor,setName,capacity,setTeamSize,randomRoster,get teamSize(){return teamSize;},get started(){return started;},get opening(){return opening?{id:opening.id,turn:opening.turn}:null;},
        get teamRim(){return teamRim;},targetRim,get fullCourtAvailable(){return human.baskets?.length===2;},get paused(){return paused;},setPaused(value){if(paused===!!value)return;paused=!!value;for(const p of teamMembers())p.guard(null);request();},get teamScore(){return {...teamScore};},
        get inbound(){return inbound?{id:inbound.id,team:inbound.team,phase:inbound.phase,pressure:inbound.pressure}:null;},mayPass,passReleased,sendCheck,get checking(){return !!check;},tryLob,requestPass,get canRequestPass(){return canRequestPass();},canShoot,canClaim,get clearRequired(){return clearTeam;},get restartTeam(){return restartTeam;},
        recordScore(id,earned,ring){
            if(mode==='team'&&!training){
                const side=teamOf(players[id-1]);
                if(opening){
                    if(id===opening.id&&earned===3){
                        opening=null;started=true;restartTeam=side;clearTeam=fullCourt()?null:side;
                        check=fullCourt()?null:{scoring:side==='own'?'rival':'own',receiving:side,flight:false};
                        request();
                    }
                    return;
                }
                if(!canShoot(id))return;
                teamScore[side]+=fullCourt()?(earned===3?3:2):(earned===3?2:1);
                restartTeam=side==='own'?'rival':'own';clearTeam=fullCourt()?null:restartTeam;
                check=fullCourt()?null:{scoring:side,receiving:restartTeam,flight:false};
                if(fullCourt())beginInbound(side,ring);
                reconcileShortRoster();request();
            }
        },
        get roster(){return [...seats.values()];},
        isBot(id){return mode==='team'?seats.has(id)&&!remoteIds.has(id):!!mode&&id===2;},
        skillsFor(id){const l=mode==='team'?seats.get(id)?.level:level;const value=levels[l??1].skill;return {mid:value,three:value,freeThrow:value,handling:value,defense:value,stamina:value,speed:value,...(mode==='team'?seats.get(id)?.skills:null)};},
        get mode(){return mode;},get level(){return level;},
        get skills(){const value=levels[level].skill;return {mid:value,three:value,freeThrow:value};}};
}
