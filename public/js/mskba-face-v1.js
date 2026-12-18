// Owner-only inputs stay in this short-lived worker. Return measurements only.
const clamp=(v,a,b)=>Math.min(b,Math.max(a,v));
const avg=(...v)=>v.reduce((a,b)=>a+b)/v.length;
const median=v=>v.sort((a,b)=>a-b)[Math.floor(v.length/2)];
const base='/vendor/mskba-face-v1/';

async function raster(url){
    const src=new URL(url,location.href);
    if(src.origin!==location.origin)throw Error('origin');
    const response=await fetch(src,{cache:'no-store',mode:'same-origin'});
    if(!response.ok||!response.headers.get('content-type')?.startsWith('image/'))throw Error('photo');
    const bitmap=await createImageBitmap(await response.blob());
    const scale=Math.min(1,768/Math.max(bitmap.width,bitmap.height));
    const canvas=new OffscreenCanvas(Math.round(bitmap.width*scale),Math.round(bitmap.height*scale));
    const ctx=canvas.getContext('2d',{willReadFrequently:true});
    ctx.drawImage(bitmap,0,0,canvas.width,canvas.height);bitmap.close();
    return ctx.getImageData(0,0,canvas.width,canvas.height);
}
function measureFront(points,{width,height}){
    if(!points)return null;
    const dx=(points[263].x-points[33].x)*width,dy=(points[263].y-points[33].y)*height;
    const angle=Math.atan2(dy,dx),c=Math.cos(angle),s=Math.sin(angle);
    const p=points.map(v=>{
        const x=(v.x-points[152].x)*width,y=(points[152].y-v.y)*height;
        return {x:x*c-y*s,y:y*c+x*s,z:v.z*width};
    });
    const eye=avg(p[33].y,p[263].y),span=p[454].x-p[234].x;
    if(eye<12||span<16||Math.abs(p[1].x-(p[234].x+p[454].x)/2)>span*.19)return null;
    const scale=clamp(.156/span,.098/eye,.117/eye);
    const y=(i,lo,hi)=>clamp(p[i].y*scale,lo,hi);
    const half=(i,j,lo,hi)=>clamp(Math.abs(p[j].x-p[i].x)*.5*scale,lo,hi);
    return {
        eye:clamp(eye*scale,.096,.119),spacing:half(468,473,.027,.039),
        brow:y(9,.116,.148),nose:y(1,.062,.091),base:y(2,.052,.079),
        noseWidth:half(98,327,.014,.025),mouth:y(13,.033,.055),
        lipWidth:half(61,291,.021,.036),jaw:half(172,397,.054,.083),
        chin:half(176,400,.027,.059),temple:half(127,356,.076,.094),
        relief:clamp((avg(p[129].z,p[358].z)-p[1].z)*scale,.012,.034),
        // Image coordinates are used only to register the generated avatar.
        uv:[152,13,2,1,33,9,10].map(i=>points[i].y),
        eyeU:Math.abs(points[473].x-points[468].x)/2,centre:avg(points[468].x,points[473].x)
    };
}
function profile(image,mask){
    const {width:w,height:h,data}=image;
    // Keep the largest face component, ignoring the neck, clothes and background.
    const queue=new Int32Array(w*h),labels=new Int32Array(w*h);
    let count=0,id=0,best=0,top,bottom;
    for(let i=0;i<mask.length;i++){
        if(labels[i]||mask[i]!==3)continue;
        let n=1;queue[0]=i;labels[i]=++id;
        for(let k=0;k<n;k++){
            const t=queue[k];
            for(const q of [t-1,t+1,t-w,t+w]){
                if(mask[q]!==3||labels[q]||Math.abs(q%w-t%w)>1)continue;
                labels[q]=id;queue[n++]=q;
            }
        }
        if(n>count){
            best=id;count=n;top=h;bottom=0;
            for(let k=0;k<n;k++){const y=Math.floor(queue[k]/w);top=Math.min(top,y);bottom=Math.max(bottom,y);}
        }
    }
    const H=bottom-top;
    if(count<.01*w*h||H<75)return null;
    const luminance=(x,y)=>{
        const i=4*(clamp(Math.round(y),0,h-1)*w+clamp(Math.round(x),0,w-1));
        return .25*data[i]+.6*data[i+1]+.15*data[i+2];
    };
    function side(sign){
        const edge=[];let hair=0;
        for(let y=top;y<=bottom;y++){
            let x=sign>0?w-1:0;
            while(x>=0&&x<w&&labels[y*w+x]!==best)x-=sign;
            // Refine the coarse segmentation boundary against full-size image contrast.
            for(let j=1;j<=.26*H;j+=3){const q=x+j*sign;if(q>=0&&q<w&&mask[y*w+q]===1)hair++;}
            let strongest=0,where=x;
            const r=Math.ceil(H*.033);
            for(let k=-r;k<=r;k++){
                const v=Math.abs(luminance(x+k+2,y)-luminance(x+k-2,y))*(1-.65*Math.abs(k)/r);
                if(v>strongest){strongest=v;where=x+k;}
            }
            edge.push(where*sign);
        }
        const at=t=>{
            const i=Math.round(clamp(t,0,1)*H),r=Math.ceil(H*.012);
            return median(edge.slice(Math.max(0,i-r),i+r+1));
        };
        let tip=0,score=-Infinity;
        for(let i=37;i<=76;i++){
            const t=i/100;
            const relief=(at(t)-avg(at(t-.12),at(t+.095)))/H;
            const line=(at(t)-at(t-.30))/H;
            const value=relief-.15*Math.abs(t-.56)-.8*Math.max(0,line-.23);
            if(value>score){score=value;tip=t;}
        }
        return {sign,at,tip,score:score-.48*hair*3/(H*H)};
    }
    const [a,b]=[side(1),side(-1)];
    const {sign,at,tip,score}=a.score>b.score?a:b;
    if(score<.005||Math.abs(a.score-b.score)<.006||Math.abs(at(tip))<3||Math.abs(at(tip))>w-4)return null;
    const mm=.17/H,tipX=at(tip);
    const base=clamp(at(tip+.095),at(tip-.17)-.03*H,at(tip-.17)+.055*H);
    // Search behind the cheek for a curved helix with contrasting inner folds.
    let ear=null,confidence=0;
    for(let u=.48;u<=.89;u+=.02)for(let v=tip-.15;v<=tip+.045;v+=.02){
        const x=(tipX-u*H)*sign,y=top+v*H;
        if(x<.11*H||x>w-.11*H||labels[Math.round(y)*w+Math.round(x)]!==best)continue;
        let sum=0;
        for(let i=0;i<16;i++){
            const angle=i*Math.PI/8,dx=.073*H*Math.cos(angle),dy=.147*H*Math.sin(angle);
            sum+=Math.abs(luminance(x+dx,y+dy)-luminance(x+.68*dx,y+.68*dy));
        }
        sum/=16;
        const quality=sum/(1+8*Math.abs(u-.69)+5*Math.abs(v-tip+.07));
        if(quality>confidence){confidence=quality;ear={z:clamp(.133-u*.183,-.026,.018),y:clamp(.084+(tip-v)*.17,.085,.109)};}
    }
    return {
        relief:clamp((tipX-base)*mm,.013,.036),
        bridge:clamp((at(tip-.09)-base)*mm,-.004,.016),
        socket:clamp((at(tip-.155)-base)*mm,-.012,.003),
        brow:clamp((at(tip-.245)-base)*mm,-.009,.013),
        forehead:clamp((at(tip-.36)-at(tip-.245))*mm,-.019,.009),
        lips:clamp((at(tip+.175)-base)*mm,-.009,.009),
        chin:clamp((at(Math.min(.92,tip+.295))-base)*mm,-.022,.008),
        ear:confidence>5?ear:null
    };
}
self.onmessage=async({data:{refs,crop}})=>{
    const result={};
    try{
        const {FaceLandmarker,ImageSegmenter,FilesetResolver}=await import(base+'vision.js');
        const wasm=await FilesetResolver.forVisionTasks(base.slice(0,-1));
        if(refs.front||crop)try{
            const task=await FaceLandmarker.createFromOptions(wasm,{baseOptions:{modelAssetPath:base+'face_landmarker.task'},runningMode:'IMAGE',numFaces:1,minFaceDetectionConfidence:.45});
            try{
                for(const key of ['front','avatar']){
                    try{
                        const im=key==='avatar'?crop:refs.front?await raster(refs.front):null;
                        if(im)result[key]=measureFront(task.detect(im).faceLandmarks[0],im);
                    }catch{}
                }
            }finally{task.close();}
        }catch{}
        if(refs.left||refs.right){
            const task=await ImageSegmenter.createFromOptions(wasm,{baseOptions:{modelAssetPath:base+'selfie_multiclass_256x256.tflite'},outputCategoryMask:true,outputConfidenceMasks:false});
            try{
                const profiles=[];
                for(const url of [refs.left,refs.right].filter(Boolean)){
                    try{
                        const image=await raster(url);
                        task.segment(image,r=>{
                            const fit=profile(image,r.categoryMask.getAsUint8Array());
                            if(fit)profiles.push(fit);
                        });
                    }catch{}
                }
                result.sides=profiles;
            }finally{task.close();}
        }
    }catch(error){result.error=String(error.message).slice(0,100);}
    self.postMessage(result);
};
