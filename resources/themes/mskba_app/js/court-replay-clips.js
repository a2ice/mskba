export function replayClips(recording){
    const frames=recording?.frames??[],clips=[];
    for(let i=0;i<frames.length&&clips.length<10;){
        const first=frames[i],id=first.camera?.clip;
        let j=i+1;
        while(j<frames.length&&frames[j].camera?.clip===id&&frames[j].camera?.selfie===first.camera?.selfie&&frames[j].t-frames[j-1].t<=750)j++;
        const end=frames[j-1],duration=end.t-first.t;
        if(Number.isInteger(id)&&id>=1&&id<=10&&!clips.some(c=>c.id===id)&&duration>=5000&&duration<=10000)
            clips.push({id,selfie:!!first.camera.selfie,duration,frames:frames.slice(i,j)});
        i=j;
    }
    return clips;
}
