// Opt-in local profiling. No network, scene traversals, or blocking GPU reads.
const buckets=[1,2,4,8,12,16,20,25,33,40,50,67,100,150,250,500,1000,Infinity];
const round=n=>Math.round(n*100)/100;
function distribution(){
    let count=0,total=0,max=0;
    const histogram=new Uint32Array(buckets.length);
    return {
        add(n){if(!Number.isFinite(n)||n<0)return;count++;total+=n;max=Math.max(max,n);let i=0;while(n>buckets[i])i++;histogram[i]++;},
        report(){let i=0,seen=0;const limit=Math.ceil(count*.95);while(i<histogram.length-1&&(seen+=histogram[i])<limit)i++;return {count,mean:count?round(total/count):null,p95UpperMs:count&&Number.isFinite(buckets[i])?buckets[i]:null,max:count?round(max):null};}
    };
}
export function createCourtDiagnostics(now=()=>performance.now()){
    let enabled=false,session=0,started=0,activeMs=0,frames=0,last=null,events=0,photoFailures=0,frameStart=0;
    let metrics=new Map(),sampleTotals=new Map(),sampleCount=0,frameValues=new Map();
    const add=(name,value)=>{let d=metrics.get(name);if(!d){d=distribution();metrics.set(name,d);}d.add(value);};
    return {
        get enabled(){return enabled;},
        get session(){return session;},
        start(){enabled=true;session++;started=now();activeMs=frames=events=photoFailures=sampleCount=0;last=null;metrics=new Map();sampleTotals=new Map();frameValues=new Map();},
        stop(){enabled=false;},
        begin(){return enabled?now():null;},
        end(name,stamp){if(enabled&&stamp!==null){frameValues.set(name,(frameValues.get(name)||0)+Math.max(0,now()-stamp));}},
        beginFrame(){if(enabled){frameStart=now();frameValues.clear();}},
        frame(elapsed){if(!enabled)return;if(elapsed>0){activeMs+=elapsed;frames++;add('frameIntervalMs',elapsed);add('frameCpuMs',now()-frameStart);for(const [name,value] of frameValues)add(name,value);}},
        photo(ok,values){if(!enabled)return;events++;if(!ok)photoFailures++;for(const [name,value] of Object.entries(values))add(name,value);},
        gpu(ms){if(enabled)add('gpuMainMs',ms);},
        sample(values){if(!enabled)return;last={...values};sampleCount++;for(const [k,v] of Object.entries(values)){if(typeof v==='number'&&Number.isFinite(v)){const old=sampleTotals.get(k)||{sum:0,max:0};old.sum+=v;old.max=Math.max(old.max,v);sampleTotals.set(k,old);}}},
        report(){return {version:1,running:enabled,wallSeconds:round((now()-started)/1000),activeSeconds:round(activeMs/1000),frames,fps:activeMs?round(frames*1000/activeMs):null,photos:events,photoFailures,samples:sampleCount,last,metrics:Object.fromEntries([...metrics].map(([k,v])=>[k,v.report()])),sampleSummary:Object.fromEntries([...sampleTotals].map(([k,v])=>[k,{mean:round(v.sum/sampleCount),max:v.max}]))};}
    };
}
// At most one outstanding query; poll readiness without synchronous readback.
export function createGpuTimer(gl,record){
    let ext=null,pending=null,active=null,lastStart=-Infinity,lastPoll=-Infinity,available=false;
    try{ext=gl.getExtension('EXT_disjoint_timer_query_webgl2');available=!!ext&&typeof gl.createQuery==='function';}catch{}
    function drop(q){if(q)try{gl.deleteQuery(q);}catch{}}
    function poll(){if(!pending)return;try{
        if(gl.getParameter(ext.GPU_DISJOINT_EXT)){drop(pending);pending=null;return;}
        if(!gl.getQueryParameter(pending,gl.QUERY_RESULT_AVAILABLE))return;
        const ms=gl.getQueryParameter(pending,gl.QUERY_RESULT)/1e6;
        drop(pending);pending=null;if(Number.isFinite(ms)&&ms>=0)record(ms);
    }catch{drop(pending);pending=null;available=false;}}
    return {
        get available(){return available;},
        begin(now){if(!available)return;if(now-lastPoll>=250){lastPoll=now;poll();}if(pending||active||now-lastStart<500)return;try{active=gl.createQuery();if(active){gl.beginQuery(ext.TIME_ELAPSED_EXT,active);lastStart=now;}}catch{drop(active);active=null;available=false;}},
        end(){if(!active)return;try{gl.endQuery(ext.TIME_ELAPSED_EXT);pending=active;}catch{drop(active);available=false;}finally{active=null;}},
        dispose(){if(active){try{gl.endQuery(ext.TIME_ELAPSED_EXT);}catch{}drop(active);}drop(pending);active=pending=null;}
    };
}
