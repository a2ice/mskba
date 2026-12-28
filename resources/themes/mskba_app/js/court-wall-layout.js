// Keep every aperture when desired positions overlap.
// Reserve the full quarter-circle swept by the door, including hardware.
export function lockerBenchLayout(opening){
    const start=opening.hasDoor===false?.475:Math.max(.475,opening.right-opening.left+.20);
    const length=1.65;
    return {start,length,center:start+length/2,depth:Math.max(3.15,start+length+.72)};
}
export function layoutWallOpenings(sources,len,height,sign){
    const gap=.12,edge=.10,limit=len/2-edge;
    const entries=sources.map((source,index)=>{
        const width=Math.min(Math.max(.1,len-2*edge),Math.max(.1,Number(source.width)||1.2));
        const p=Math.max(0,Math.min(100,Number(source.position)||0))/100;
        return {source,index,width,center:-sign*(p-.5)*Math.max(0,len-width-2*edge)};
    }).sort((a,b)=>a.center-b.center||a.index-b.index);
    const total=entries.reduce((sum,e)=>sum+e.width,0),space=Math.max(.01,len-2*edge-gap*Math.max(0,entries.length-1));
    if(total>space)for(const e of entries)e.width*=space/total;
    let cursor=-limit;
    for(const e of entries){e.left=Math.max(cursor,e.center-e.width/2);e.right=e.left+e.width;cursor=e.right+gap;}
    cursor=limit;
    for(let i=entries.length-1;i>=0;i--){
        const e=entries[i];if(e.right>cursor){e.right=cursor;e.left=cursor-e.width;}cursor=e.left-gap;
    }
    return entries.map((e,i)=>{
        const s=e.source,mid=(e.left+e.right)/2;
        const opening={left:e.left,right:e.right,height:Math.min(height,Math.max(.1,Number(s.height)||2.1)),sign:s.sign,hasDoor:s.hasDoor,doorColor:s.doorColor,
            type:s.type||'exit',primary:!!s.primary,targetUrl:s.targetUrl||null,targetCourtId:s.targetCourtId??null,outward:sign,
            ...(s.adjacent?{adjacent:s.adjacent}:{}),...(s.doorSwing?{doorSwing:s.doorSwing}:{})};
        if(['exit','passage'].includes(opening.type)){
            const left=i?(entries[i-1].right+e.left)/2:-len/2;
            const right=i+1<entries.length?(e.right+entries[i+1].left)/2:len/2;
            opening.adjacentWidth=Math.max(e.width,2*Math.min(mid-left,right-mid));
        }
        if(['locker_men','locker_women','locker_shared','toilet','storage'].includes(opening.type)){
            const left=i?(entries[i-1].right+e.left)/2:-len/2;
            const right=i+1<entries.length?(e.right+entries[i+1].left)/2:len/2;
            opening.roomWidth=Math.max(e.width,Math.min(Math.max(3,e.width+1.15),2*Math.min(mid-left,right-mid)));
            opening.roomDepth=opening.type.startsWith('locker_')&&opening.roomWidth>=2.1?lockerBenchLayout(opening).depth:3.15;
        }
        return opening;
    });
}
export function freeWallCenter(len,width,bottom,height,desired,obstacles){
    const lo=-len/2+width/2,hi=len/2-width/2;
    if(lo>hi)return null;
    const blocked=obstacles.filter(o=>bottom<o.top&&bottom+height>o.bottom)
        .map(o=>[o.left-width/2-.025,o.right+width/2+.025]);
    const clamp=x=>Math.max(lo,Math.min(hi,x));
    const candidates=[clamp(desired),lo,hi,...blocked.flatMap(([l,r])=>[clamp(l),clamp(r)])];
    return candidates.filter(x=>!blocked.some(([l,r])=>x>l+1e-7&&x<r-1e-7))
        .sort((a,b)=>Math.abs(a-desired)-Math.abs(b-desired))[0]??null;
}
