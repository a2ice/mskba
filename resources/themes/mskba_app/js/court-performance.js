// Display pacing and simulation are deliberately independent.
// The existing projectile integrator remains the source of truth for ball physics.
export const ACTOR_STEP_MS=1000/60;
export const BALL_STEP_MS=1000/240;
export function createSimulationClock(step=ACTOR_STEP_MS,maxSteps=6){
    let debt=0;
    return {
        advance(ms,tick){
            debt=Math.min(step*maxSteps,debt+Math.max(0,Math.min(100,Number(ms)||0)));
            let count=0;
            while(debt+1e-7>=step&&count<maxSteps){debt=Math.max(0,debt-step);tick(step);count++;}
            return count;
        },
        reset(){debt=0;},
        get remainder(){return debt;}
    };
}
export function createFramePacer(){
    let next=null;
    return {
        accept(now,fps){
            if(!fps){next=null;return true;}
            const interval=1000/fps;
            if(next===null){next=now+interval;return true;}
            if(now+1.5<next)return false;
            next+=interval*Math.max(1,Math.floor((now-next)/interval)+1);
            return true;
        },
        reset(){next=null;}
    };
}
// Only local eco practice can slow down. 15 Hz stays above the clock's
// 100 ms catch-up limit and leaves room for one missed display refresh.
export function createPracticePacer(){
    let quietSince=null,resting=false;
    return {
        reset(){quietSince=null;resting=false;},
        wake(){const was=resting;quietSince=null;resting=false;return was;},
        observe(now,active){
            if(active)quietSince=null;
            else quietSince??=now;
            resting=quietSince!==null&&now-quietSince>=4000;
        },
        get resting(){return resting;}
    };
}

export const DEFAULT_GRAPHICS_MODE='medium';
export function graphicsProfile(mode=DEFAULT_GRAPHICS_MODE,mobile=false,experiment=false){
    if(mode==='medium')return {fps:30,dpr:1.5,pixels:900000,antialias:true,anisotropy:8,shadows:false};
    if(experiment){
        if(mode==='eco')return {fps:30,dpr:.85,pixels:350000,antialias:false,anisotropy:2,shadows:false};
        if(mode==='high')return {fps:60,dpr:1.75,pixels:1800000,antialias:true,anisotropy:16,shadows:true};
        if(mode==='max')return {fps:0,dpr:2,pixels:2500000,antialias:true,anisotropy:16,shadows:true};
        return mobile?{fps:30,dpr:1,pixels:550000,antialias:false,anisotropy:4,shadows:false}:{fps:60,dpr:1.5,pixels:1500000,antialias:true,anisotropy:8,shadows:true};
    }
    if(mode==='eco')return {fps:30,dpr:1,pixels:650000};
    if(mode==='high')return {fps:60,dpr:1.75,pixels:1800000};
    if(mode==='max')return {fps:0,dpr:2,pixels:2500000};
    return mobile?{fps:30,dpr:1.25,pixels:950000}:{fps:60,dpr:1.75,pixels:2000000};
}
// Context creation hints cannot be changed by resizing the drawing buffer.
export function courtContextOptions(mode,mobile,experiment,play){
    const profile=graphicsProfile(mode,mobile,experiment);
    const preferLow=mode==='medium'||experiment&&(mode==='eco'||(mobile&&mode!=='high'&&mode!=='max'));
    return {
        antialias:profile.antialias??true,
        powerPreference:play&&!preferLow?'high-performance':'low-power'
    };
}

export function createPerfStats(){
    let samples=0,elapsed=0,simulation=0,render=0,steps=0,actorCalls=0,ballCalls=0;
    let last={fps:0,simulationMs:0,renderMs:0,actorSteps:0,actorCalls:0,ballCalls:0};
    return {
        record(ms,sim,draw,counters={}){
            if(ms<=0)return;
            elapsed+=ms;samples++;simulation+=sim;render+=draw;steps+=counters.actorSteps??0;actorCalls+=counters.actorCalls??0;ballCalls+=counters.ballCalls??0;
            if(elapsed>=1000){const factor=1000/elapsed;last={fps:Math.round(samples*factor),simulationMs:simulation/samples,renderMs:render/samples,actorSteps:Math.round(steps*factor),actorCalls:Math.round(actorCalls*factor),ballCalls:Math.round(ballCalls*factor)};samples=elapsed=simulation=render=steps=actorCalls=ballCalls=0;}
        },
        get snapshot(){return {...last};},
        reset(){samples=elapsed=simulation=render=steps=actorCalls=ballCalls=0;}
    };
}

// Scene slots are reused when ball possession changes. Inspect the active slots
// at each substep, not a stale list of initial owners.
export function advanceLocalBalls(balls,clock,dt,viewport,collide,beforeStep=()=>{},diagnostics=null){
    const counts={actorSteps:0,actorCalls:0,ballCalls:0};
    const simulationStart=diagnostics?.begin()??null;
    clock.advance(dt,slice=>{
        counts.actorSteps++;beforeStep(slice);
        for(const ball of balls){
            if(!ball.player.sceneVisible)continue;
            ball.update(slice,viewport,true,'actor');counts.actorCalls++;
        }
        const collidable=balls.map(ball=>ball.collisionBody()).filter(Boolean);
        if(collidable.length>1&&collidable.some(body=>body.moving)){
            let remaining=slice;
            while(remaining>1e-7){
                const h=Math.min(BALL_STEP_MS,remaining);
                for(const ball of balls)if(ball.player.sceneVisible&&ball.player.airborne){ball.update(h,viewport,true,'ball');counts.ballCalls++;}
                collide();remaining-=h;
            }
        }else{
            for(const ball of balls)if(ball.player.sceneVisible&&ball.player.airborne){ball.update(slice,viewport,true,'ball');counts.ballCalls++;}
        }
    });
    diagnostics?.end('physicsMs',simulationStart);
    const renderStart=diagnostics?.begin()??null;
    let active=false;
    for(const ball of balls){
        if(ball.update(dt,viewport,false,'render')||ball.active())active=true;
    }
    diagnostics?.end('actorVisualMs',renderStart);
    return {active,counts};
}
export function collideLocalBalls(balls,normal,radius=.12){
    let changed=false;
    const bodies=balls.map((ball,index)=>({index,body:ball.collisionBody()})).filter(entry=>entry.body);
    for(let i=0;i<bodies.length;i++)for(let j=i+1;j<bodies.length;j++){
        const a=bodies[i].body,b=bodies[j].body;
        if(!a||!b||!a.moving&&!b.moving)continue;
        normal.copy(b.position).sub(a.position);
        const distance=normal.length();
        if(distance>=2*radius)continue;
        if(distance<1e-8)normal.set(1,0,0);else normal.divideScalar(distance);
        const overlap=(2*radius-distance+.0002)/2;
        a.position.addScaledVector(normal,-overlap);b.position.addScaledVector(normal,overlap);
        a.position.y=Math.max(radius,a.position.y);b.position.y=Math.max(radius,b.position.y);
        const approaching=a.velocity.dot(normal)-b.velocity.dot(normal);
        if(approaching>0){
            const impulse=approaching*(1+.78)/2;
            balls[bodies[i].index].receiveImpact(normal.clone().multiplyScalar(-impulse),a.velocity);
            balls[bodies[j].index].receiveImpact(normal.clone().multiplyScalar(impulse),b.velocity);
            bodies[i].body=balls[bodies[i].index].collisionBody();bodies[j].body=balls[bodies[j].index].collisionBody();
        }
        changed=true;
    }
    return changed;
}
