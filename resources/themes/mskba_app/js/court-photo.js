// A shutter is either captured immediately or simulated. Never queue stale poses.
export function photoProfile(quality){
    if(quality==='eco')return {width:360,height:480,interval:30000};
    if(quality==='high'||quality==='max')return {width:720,height:960,interval:8000};
    return {width:540,height:720,interval:15000};
}
export function createPhotoGate(now=()=>performance.now()){
    let busy=false,disposed=false,last=-Infinity;
    return {
        get busy(){return busy;},
        canStart(interval){return !disposed&&!busy&&now()-last>=interval;},
        run(interval,task){
            if(!this.canStart(interval))return null;
            busy=true;last=now();
            let result;
            try{result=task();}catch(e){result=Promise.reject(e);}
            return Promise.resolve(result).then(value=>disposed?null:value,()=>null).finally(()=>{busy=false;});
        },
        dispose(){disposed=true;}
    };
}
export function flipPhotoRows(source,destination,width,height){
    const row=width*4;
    for(let y=0;y<height;y++)destination.set(source.subarray((height-1-y)*row,(height-y)*row),y*row);
}
export function encodePhotoCanvas(canvas,quality=.84){
    // No toDataURL or synchronous encoder fallback.
    return new Promise((resolve,reject)=>{
        if(typeof canvas.toBlob!=='function'){reject(new Error('Asynchronous JPEG unavailable'));return;}
        canvas.toBlob(blob=>blob?resolve(blob):reject(new Error('JPEG encoding failed')),'image/jpeg',quality);
    });
}
export function createPhotoAlbum(limit=10,urls=URL){
    const photos=[];let serial=0,disposed=false;
    const release=photo=>{if(photo?.src)urls.revokeObjectURL(photo.src);};
    return {
        photos,
        add(job,blob,time){
            if(disposed||!blob)return false;
            const src=urls.createObjectURL(blob);
            photos.unshift({id:++serial,bot:job.bot,author:job.author,caption:job.caption,kind:job.kind,src,time});
            while(photos.length>limit)release(photos.pop());
            return true;
        },
        dispose(){disposed=true;for(const photo of photos)release(photo);photos.length=0;}
    };
}
