// A short jitter buffer preserves the owner's actual trajectory, including
// rebounds and scores. Rendering advances on the local animation clock.
export function createBallPlayback(){
    const buffer=[];
    let cursor=null,wait=0,latest=-1,previous=null;
    let delay=420;
    function setDelay(value){delay=value;}
    function clear(){buffer.length=0;cursor=null;wait=0;latest=-1;previous=null;}
    function push(frames){
        let added=false;
        const starved=buffer.length===1&&cursor>=buffer[0].time;
        for(const frame of frames){
            if(!Number.isFinite(frame.time)||frame.sequence<=latest)continue;
            latest=frame.sequence;
            if(previous&&frame.time<=previous.time)continue;
            if(!buffer.length&&previous)buffer.push(previous);
            buffer.push(frame);previous=frame;added=true;
        }
        // Keep bounded memory even when a spectator's tab is backgrounded.
        if(buffer.length>180){
            buffer.splice(0,buffer.length-180);
            cursor=buffer[0].time;wait=delay;
        }
        if(cursor===null&&buffer.length){cursor=buffer[0].time;wait=delay;}
        else if(added&&starved&&buffer.length>1){
            const a=buffer[0],b=buffer[1];
            if(!a.flying&&!a.dribbling&&(b.flying||b.dribbling||a.position.some((v,i)=>Math.abs(v-b.position[i])>.001)))wait=delay;
            else if(a.flying||a.dribbling)wait=Math.min(120,delay/2);
        }
        return added;
    }
    function advance(dt){
        if(!buffer.length)return null;
        dt=Math.max(0,Math.min(150,dt));
        const first=buffer[0];
        if(wait>0){wait=Math.max(0,wait-dt);return {a:first,b:first,t:0,active:true};}
        if(buffer.length>1){
            // A long gap between idle samples is not a motion path.
            if(buffer[1].time-first.time>550&&!first.flying&&!first.dribbling){
                cursor=Math.max(cursor,buffer[1].time-33);
            }
            const queued=buffer.at(-1).time-cursor;
            const speed=queued>900?1.12:queued<160&&buffer.at(-1).flying ? .92:1;
            cursor=Math.min(buffer.at(-1).time,cursor+dt*speed);
            while(buffer.length>1&&buffer[1].time<=cursor)buffer.shift();
        }
        const a=buffer[0],b=buffer[1]??a;
        const t=b===a||(a.resetSerial!=null&&b.resetSerial!=null&&a.resetSerial!==b.resetSerial)?0:Math.max(0,Math.min(1,(cursor-a.time)/Math.max(1,b.time-a.time)));
        return {a,b,t,active:buffer.length>1||wait>0};
    }
    return {push,advance,clear,setDelay};
}
