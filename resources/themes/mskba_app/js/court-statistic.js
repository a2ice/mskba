import {receiveSeatedBall,seatedHandProp} from './court-bench.js';
import * as T from 'three';
import {freeWallCenter} from './court-wall-layout.js';
import {createAthlete} from './court-athlete.js';
import {randomBotName} from './court-photo-captions.js';

export const STATISTIC_ID=1001;
const V=(...xyz)=>new T.Vector3(...xyz);
const width=1.35,depth=.62;
// One instanced draw, no light, shadow map, animated texture or extra renderer.
// The local positive Z axis points from the operator toward the court.
function laptop(center,sign){
    const parts=[],tilt=.20;
    const add=(x,y,z,w,h,d,color,angle=0)=>parts.push({x,y,z,w,h,d,color,angle});
    add(0,.009,0,.382,.018,.235,0x485569);
    add(0,.019,-.076,.105,.002,.052,0x83909c);
    for(let row=0;row<5;row++)for(let col=0;col<13;col++)
        add((col-6)*.026,.020,row*.026-.025,.023,.003,.021,0x18202d);
    const lidStart=parts.length;
    function panel(x,y,w,h,depth,color){
        add(x,.018+y*Math.cos(tilt)+depth*Math.sin(tilt),.107+y*Math.sin(tilt)-depth*Math.cos(tilt),w,h,.003,color,tilt);
    }
    panel(0,.122,.382,.244,0,0x232e41);
    panel(0,.124,.355,.209,.004,0xc0e2e8);
    panel(0,.212,.355,.033,.007,0x21617b);
    panel(-.106,.212,.10,.009,.010,0xf5ffff);
    for(let r=0;r<6;r++){
        const y=.178-r*.027;
        panel(0,y,.34,.024,.007,r%2?0xa9d2db:0xe9fafa);
        for(let c=0;c<4;c++)
            panel(-.13+c*.087,y,.036+((r+c)%3)*.011,.006,.010,c===3?0x13876a:0x42657c);
    }
    const mesh=new T.InstancedMesh(new T.BoxGeometry(),new T.MeshLambertMaterial({side:T.FrontSide}),parts.length);
    mesh.name='court-desk-laptop';mesh.position.set(center,.778,-sign*1.013);
    mesh.rotation.y=sign===1?Math.PI:0;
    const dummy=new T.Object3D();
    parts.forEach(({x,y,z,w,h,d,color,angle},i)=>{
        dummy.position.set(x,y,z);dummy.scale.set(w,h,d);dummy.rotation.x=angle;dummy.updateMatrix();
        mesh.setMatrixAt(i,dummy.matrix);mesh.setColorAt(i,new T.Color(color));
    });
    // A fixed oriented hit box is sufficient for the few millimetres of travel.
    const hinge=new T.Object3D();
    hinge.name='court-laptop-lid';hinge.position.set(0,.018,.107);hinge.rotation.x=tilt;
    mesh.add(hinge);
    hinge.userData.lidBounds=new T.Box3(V(-.191,0,-.012),V(.191,.244,.002));
    const axis=V(0,0,1).applyQuaternion(mesh.quaternion);
    const rest=mesh.instanceMatrix.array.slice(),rotation=new T.Matrix4(),matrix=new T.Matrix4();
    let age=1,amplitude=0;
    hinge.userData.lidImpact=(normal,speed,point,gain=1)=>{
        const direction=normal.dot(axis);
        const residual=age<.85?amplitude*Math.exp(-age*4)*Math.cos(age*22):0;
        const boost=1.5+.5*T.MathUtils.smoothstep(speed,1,8);
        amplitude=T.MathUtils.clamp(residual+3*boost*gain*Math.sign(direction||1)*Math.min(.036,.012+.003*speed),-.24,.24);
        age=0;
    };
    mesh.tickLid=dt=>{
        if(age>=.85)return false;
        age+=dt;
        if(age>=.85)mesh.instanceMatrix.array.set(rest.subarray(lidStart*16),lidStart*16);
        else{
            const angle=amplitude*Math.sin(age*22)*Math.exp(-age*4);
            rotation.makeRotationX(angle);
            rotation.setPosition(0,.018*(1-Math.cos(angle))+.107*Math.sin(angle),.107*(1-Math.cos(angle))-.018*Math.sin(angle));
            for(let i=lidStart;i<parts.length;i++)mesh.setMatrixAt(i,matrix.fromArray(rest,i*16).premultiply(rotation));
        }
        mesh.instanceMatrix.needsUpdate=true;
        return age<.85;
    };
    mesh.computeBoundingSphere();return mesh;
}

export function informationTableCenter(span,position,sign,blocked=[]){
    const len=span-.30;
    const desired=-sign*(T.MathUtils.clamp(Number(position)||0,0,100)/100-.5)*Math.max(0,len-width-.20);
    const at=freeWallCenter(len,width+.20,0,1.85,desired,blocked);
    return at===0?0:at;
}

// Shared geometry for the public model and the editor. The existing collision
// system sees the real tabletop, legs, chair and the solid floor footprints.
export function addInformationTable(model,cfg,addBox,mat){
    const setting=cfg.indoor&&cfg.informationTable;
    if(!setting)return null;
    const wall=model.children.find(o=>o.name===setting.wall);
    if(!wall)return null;
    const short=setting.wall.startsWith('end_'),sign=setting.wall.endsWith('_1')?1:-1;
    const span=(short?cfg.W:cfg.L)+1,blocked=[];
    model.updateMatrixWorld(true);
    const inverse=wall.matrixWorld.clone().invert();
    wall.traverse(o=>{
        const e=o.userData.entrance;
        if(!e)return;
        // Allow both directions of the full door swing; never block an exit.
        const margin=e.hasDoor===false?.25:e.right-e.left+.16;
        blocked.push({left:e.left-margin,right:e.right+margin,bottom:0,top:2});
    });
    const seating=[];
    model.traverse(o=>{
        if(o.name==='bench-seat'&&o.isMesh){
            const b=new T.Box3().setFromObject(o).applyMatrix4(inverse);
            const near=Math.min(b.min.z*sign,b.max.z*sign),far=Math.max(b.min.z*sign,b.max.z*sign);
            if(near<.2&&far>-1.9)seating.push({left:b.min.x-.16,right:b.max.x+.16,depth:-near});
        }else if(o.userData.ballRim&&short&&!o.userData.ballScoring?.sideHoop&&!['wall','ceiling'].includes(cfg.mount)){
            // Only floor-mounted end baskets need a reserved footprint.
            // A wall-mounted side hoop/rim is overhead, not floor furniture.
            const at=o.getWorldPosition(V()).applyMatrix4(inverse);
            if(at.z*sign<0&&at.z*sign>-3.1)blocked.push({left:at.x-.85,right:at.x+.85,bottom:0,top:2});
        }
    });
    const center=informationTableCenter(span,setting.position,sign,blocked);
    if(center===null)return null;
    // Keep the selected longitudinal position; move the whole desk assembly
    // inward when a seat/roll occupies that part of the wall.
    const back=setting.statistic?.2475:1.19-depth/2;
    const offset=Math.max(0,...seating.filter(s=>center+width/2+.10>s.left&&center-width/2-.10<s.right)
        .map(s=>s.depth+.25-back));
    const root=new T.Group();root.name='court-information-table';
    root.position.copy(wall.position).add(V(0,0,-sign*offset).applyQuaternion(wall.quaternion));
    root.rotation.copy(wall.rotation);model.add(root);
    root.userData.informationTable={wall:setting.wall,position:setting.position,center,offset,statistic:!!setting.statistic};
    const wood=mat(0x9f7753),frame=mat(0x555f68);
    const group=(name)=>{const g=new T.Group();g.name=name;g.userData.courtTableObstacle=true;root.add(g);return g;};
    const box=(g,w,h,d,x,y,z,m)=>{const o=addBox(g,w,h,d,center+x,y,-sign*z,m);o.userData.ballCollider=true;return o;};
    const table=group('court-information-desk');
    box(table,width,.065,depth,0,.745,1.19,wood);
    for(const x of [-.59,.59])for(const z of [.94,1.44])box(table,.045,.71,.045,x,.355,z,frame);
    if(setting.statistic){
        const device=laptop(center,sign);
        root.add(device);
        const shake=device.getObjectByName('court-laptop-lid').userData.lidImpact;
        for(const part of table.children)part.userData.lidImpact=(normal,speed,point)=>{
            const distance=device.getWorldPosition(V()).distanceTo(point);
            shake(normal,speed,point,.88/(1+distance));
        };
        const chair=group('court-statistic-chair');
        box(chair,.45,.065,.44,0,.45,.48,wood);
        for(const x of [-.17,.17])for(const z of [.31,.65])box(chair,.035,.42,.035,x,.21,z,frame);
        box(chair,.43,.32,.045,0,.68,.27,wood);
        root.userData.statisticSeat={point:[center,0,-sign*.48],inward:[0,0,-sign],top:.4825,
            courtId:setting.courtId,appearance_fixed:setting.appearance_fixed,face_variant:setting.face_variant,shirt_color:setting.shirt_color,venueShirtColor:setting.venueShirtColor,
            gender:setting.gender==='male'?'male':'female',context:setting.context==='advertising'?'advertising':'event',
            height:setting.height,weight:setting.weight,skin_tone:setting.skin_tone,hair_color:setting.hair_color,
            hairstyle:setting.hairstyle,court_color:setting.court_color,court_top:setting.court_top,court_shirt:setting.court_shirt,court_number:setting.court_number,court_shorts:setting.court_shorts,chest_volume:setting.chest_volume,headwear:setting.headwear,facial_hair:setting.facial_hair};
    }
    return root;
}

// A fixed, seated person, not a playing actor or a bench roster member.
// Reuses the existing athlete mesh, appearance and visibility/LOD pipeline.
// The desk blocks floor dribbles and standing kicks.
const deskActions=['spin','place'];
export function createCourtStatistic(scene,request,visibility=null,faceMode=null){
    let config=null,model=null,point=null,inward=null,attention=null,yaw=0,idleTime=0,idleKind='watch',phone=0,scroll=0,call=0,talk=0;
    let name=null,namedGender=null,guide=null;
    let seated=null;
    function release(){
        if(!seated?.ball)return;
        const ball=seated.ball;
        seated.ball=null;
        if(ball.benchHolding)ball.releaseBench(ball.ball.clone(),inward.clone().multiplyScalar(1.8).setY(.85));
    }
    function receive(player,pos,vel){
        if(!seated||guide||vel.dot(inward)>-.42||vel.lengthSq()>4.8**2)return false;
        const delta=pos.clone().sub(seated.model.feet);
        if(delta.y<.94||delta.y>1.34||Math.abs(delta.x*inward.z-delta.z*inward.x)>.245)return false;
        if(!receiveSeatedBall(seated,player,pos,vel,deskActions,.36))return false;
        seated.ballPlace={target:point.clone().addScaledVector(inward,.76).addScaledVector(V(-inward.z,0,inward.x),.38).setY(.91)};
        phone=call=scroll=keys=gaze=0;request();return true;
    }
    function guideActor(){
        if(!model||!config)return null;
        if(guide)return guide;
        release();
        const side=V(inward.z,0,-inward.x);
        const corner=point.clone().addScaledVector(side,1.12);
        const path=[corner,corner.clone().addScaledVector(inward,1.42)];
        guide={name,statistician:true,feet:model.feet,time:0,speed:0,
            guard(goal,_,speed){this.goal=goal;this.speed=speed;},
            stop(){this.goal=null;},visitFace(dir){model.face(dir);},
            step(dt){
                this.time+=dt;
                const sit=Math.max(0,1-this.time/.42);
                if(!sit&&this.goal){
                    const d=(path[0]??this.goal).clone().sub(model.feet).setY(0);
                    const gap=d.length();
                    if(gap<.15&&path.length)path.shift();
                    model.walk(d.normalize(),Math.min(Math.max(0,gap-(path.length?0:.75)),dt*this.speed),dt);
                }else model.walk(inward,0,dt);
                model.tick(dt);
                model.render(dt,false,false,false,0,true,sit?{sit,hip:(config.top+.10)/(model.height/1.85)}:null);
            }};
        return guide;
    }
    let visitor=null,visitDelay=0;
    let typing=0,look=0,nextLook=2.5,gaze=0,keys=0;
    function typeAnswer(){
        typing=.5+Math.random();
        look=typing+.35;nextLook=look+4+Math.random()*6;
        request();
    }
    function invite(bot,human){
        if(!model||guide||attention||visitor||visitDelay>0||!point||!bot.parked)return null;
        const goal=point.clone().addScaledVector(inward,1.86);
        const nearby=()=>human?.visible&&human.feet.distanceTo(goal)<2.1;
        if(nearby()||bot.feet.distanceTo(goal)>14||bot.feet.clone().sub(point).dot(inward)<1.3)return null;
        const visit={goal,point,bot,reply:false,watch:false,ttl:19,
            valid:()=>visitor===visit&&!attention&&!guide&&!nearby()&&bot.visible&&!bot.carrying,
            listen(reply){visit.watch=true;visit.reply=reply;},
            end(){if(visitor===visit){visitor=null;visitDelay=9+Math.random()*10;}},
        };
        visitor=visit;return visit;
    }
    function clear(){release();seated=null;typing=look=gaze=keys=0;nextLook=2.5;visitor=null;visitDelay=0;guide=null;model?.dispose();model=null;attention=null;yaw=0;idleTime=0;idleKind='watch';phone=scroll=call=talk=0;}
    function rebuild(cfg,geometry){
        clear();config=null;point=inward=null;
        const table=geometry.children.find(o=>o.name==='court-information-table');
        if(!table?.userData.statisticSeat)return;
        config={...table.userData.statisticSeat};
        const key='mskba:statistic:v1:'+config.courtId;
        if(!config.appearance_fixed&&config.courtId){
            let look;
            try{look=JSON.parse(sessionStorage.getItem(key));}catch{}
            if(!look){
                const pick=a=>a[Math.floor(Math.random()*a.length)];
                const signature=v=>[v.gender,v.hairstyle,v.hair_color,v.skin_tone,v.face_variant].join(':');
                const used=new Set();
                try{for(let i=0;i<sessionStorage.length;i++){const k=sessionStorage.key(i);if(k.startsWith('mskba:statistic:v1:')){const v=JSON.parse(sessionStorage.getItem(k));if(v)used.add(signature(v));}}}catch{}
                for(let attempt=0;attempt<100;attempt++){
                    const gender=pick(['female','male']);
                    look={gender,hairstyle:pick(gender==='female'?['female_ponytail','female_short','female_bangs']:['male_short','male_buzz','male_curls','male_bald']),hair_color:pick(['black','dark_brown','brown','blond','ginger']),skin_tone:pick(['light','warm','tan','brown']),face_variant:pick(gender==='female'?[0,1,2]:[0,1]),name:randomBotName([],gender),height:gender==='female'?170:185,weight:gender==='female'?60:79,facial_hair:'none'};
                    if(!used.has(signature(look)))break;
                }
                try{sessionStorage.setItem(key,JSON.stringify(look));}catch{}
            }
            Object.assign(config,look,{court_top:'regular',court_number:'hide',shirt_color:config.venueShirtColor});
        }
        if(config.name){name=config.name;namedGender=config.gender;}else if(namedGender!==config.gender||!name){namedGender=config.gender;name=randomBotName([],namedGender);}
        geometry.updateMatrixWorld(true);
        point=table.localToWorld(V(...config.point));
        inward=V(...config.inward).transformDirection(table.matrixWorld);
    }
    function update(dt,active){
        if(!active||!config){if(model)clear();return false;}
        if(!model){
            model=createAthlete(scene,STATISTIC_ID,'#566b82',request,visibility);
            const female=config.gender==='female';
            const height=T.MathUtils.clamp(Number(config.height)||(female?170:185),140,230);
            const weight=T.MathUtils.clamp(Number(config.weight)||(female?60:79),45,180);
            model.configure({height:height/185,weight,width:T.MathUtils.clamp(Math.sqrt(weight/80),.7,1.45)},
                {botHead:true,faceMode,faceVariant:Number(config.face_variant),statisticShirtColor:config.shirt_color,gender:config.gender,uniform_kit:'street_black',skin_tone:config.skin_tone??'warm',hair_color:config.hair_color??'dark_brown',
                    headwear:config.headwear,hairstyle:config.hairstyle??(female?'female_ponytail':'male_short'),facial_hair:female?'none':config.facial_hair??'none',court_color:config.court_color,court_top:config.court_top,court_shirt:config.court_shirt,court_number:config.court_number,court_shorts:config.court_shorts,chest_volume:config.chest_volume??'medium'});
            model.setNumber('00');model.feet.copy(point);model.orient(inward);
            seated={model,seat:{inward},ball:null};
        }
        visitDelay=Math.max(0,visitDelay-dt);
        if(visitor&&(!visitor.valid()||(visitor.ttl-=dt)<=0))visitor.end();
        if(guide){guide.step(dt);return true;}
        if(seated.ball&&!seated.ball.benchHolding)seated.ball=null;
        if(seated.ball){
            const t=seated.ballClock+=dt,spin=seated.ballKind==='spin';
            const prop=seatedHandProp(seated,t);
            model.tick(dt);
            model.render(dt,false,false,false,0,true,{sit:1,hip:(config.top+.10)/(model.height/1.85),standing:0,rest:0,ballProp:prop,ballKind:seated.ballKind});
            const tip=spin&&model.spinTip();
            const world=tip?tip.add(V(0,.12,0)):prop.applyAxisAngle(V(0,1,0),model.heading).add(model.feet);
            seated.ball.positionBench(world,spin?t*2:t*.4,spin);
            if(t>=(spin?5:1.3))release();
            return true;
        }
        const focus=attention??(visitor?.watch?visitor.bot.feet:null);
        idleTime-=dt;
        if(idleTime<=0){
            const actions=['watch','watch','scroll','phone-call','talk'];
            idleKind=actions[Math.floor(Math.random()*actions.length)];
            idleTime=4+Math.random()*9;
        }
        const blend=(v,n)=>T.MathUtils.lerp(v,n,1-Math.exp(-dt*7));
        nextLook-=dt;
        if(nextLook<=0){
            if(Math.random()<.54)typeAnswer();
            else{look=1+Math.random()*1.5;nextLook=look+3+Math.random()*6;}
        }
        const working=look>0;
        gaze=blend(gaze,working?1:0);
        keys=T.MathUtils.lerp(keys,typing>0?1:0,1-Math.exp(-dt*14));
        typing=Math.max(0,typing-dt);look=Math.max(0,look-dt);
        const scrolling=!working&&!focus&&idleKind==='scroll',calling=!working&&!focus&&idleKind==='phone-call';
        phone=blend(phone,scrolling||calling?1:0);scroll=blend(scroll,scrolling?1:0);
        call=blend(call,calling?1:0);talk=blend(talk,attention?.isVector3 ? .35 :visitor?.watch?(visitor.reply ? .75 : 0):(idleKind==='talk'||calling? .6:0));
        let target=focus||scrolling||calling?0:Math.sin(idleTime*.65)*.45;
        if(focus){
            const direction=focus.clone().sub(point);
            const angle=Math.atan2(direction.x,direction.z)-model.heading;
            target=T.MathUtils.clamp(Math.atan2(Math.sin(angle),Math.cos(angle)),-1.15,1.15);
        }
        yaw=T.MathUtils.lerp(yaw,target*(1-gaze),1-Math.exp(-dt*7));
        model.tick(dt);
        model.render(dt,false,false,false,0,true,{sit:1,hip:(config.top+.10)/(model.height/1.85),standing:0,headYaw:attention?0:yaw,gazeTarget:attention,talk,phone,scroll,phoneCall:call,headDown:scroll*.58+gaze*.54,typing:keys,keyboardY:.817/(model.height/1.85),keyboardZ:.433/model.physicalWidth,rest:0});
        return true;
    }
    return {rebuild,update,receive,clear,dispose:clear,guideActor,invite,typeAnswer,
        resetGuide(){if(guide&&model){model.feet.copy(point);model.orient(inward);}guide=null;},
        attention(id,from){attention=id===STATISTIC_ID&&from?from.clone():null;},
        get target(){return model&&config?{id:STATISTIC_ID,statistic:true,name,context:config.context,feet:point,height:model.height*.65,heading:model.heading,lift:0}:null;},
        get assetsLoading(){return !!model?.loading;},
        get exists(){return !!config;}
    };
}
