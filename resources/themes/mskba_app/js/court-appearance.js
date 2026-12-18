import {CanvasTexture, SRGBColorSpace} from 'three';

function surface(w,h,read=false) {
    const canvas=document.createElement('canvas');
    canvas.width=w;canvas.height=h;
    return canvas.getContext('2d',{willReadFrequently:read});
}

// Extract proportions once from the opaque silhouette. Ignore transparent padding
// and faint shadows. Measurements below are fractions of standing height.
export function measureFigure(image) {
    const height=1024, width=Math.round(image.naturalWidth*height/image.naturalHeight);
    if(width<160||width>1600)return null;
    const ctx=surface(width,height,true);
    ctx.drawImage(image,0,0,width,height);
    const pixels=ctx.getImageData(0,0,width,height).data;
    const spans=[];
    for(let y=0;y<height;y++){
        let left=width,right=-1;
        for(let x=0;x<width;x++){
            if(pixels[(y*width+x)*4+3]<170)continue;
            left=Math.min(left,x);right=x;
        }
        if(right-left>5)spans[y]={left,right,size:right-left+1,mid:(left+right)/2};
    }
    const top=spans.findIndex(Boolean),size=spans.length-top;
    if(top<0||size<480)return null;
    const line=f=>spans[top+Math.round(f*size)];
    const face=line(.075),body=line(.35);
    if(!face||!body||face.size>size*.21||body.size<size*.22||body.size>size*.65)return null;
    let neck=.135;
    for(let i=112;i<=154;i+=2){
        if(line(i/1000)?.size<line(neck)?.size)neck=i/1000;
    }
    neck=Math.max(.132,neck);
    const center=body.mid;
    function sample(x,y,r=6){
        const rgb=[[],[],[]];
        for(let j=-r;j<=r;j++)for(let i=-r;i<=r;i++){
            const start=4*((top+Math.round(size*y)+j)*width+Math.round(x)+i);
            if(!Number.isFinite(start)||start<0||start+3>=pixels.length||pixels[start+3]<190)continue;
            rgb.forEach((list,k)=>list.push(pixels[start+k]));
        }
        if(!rgb[0].length)return null;
        return '#'+rgb.map(list=>list.sort((a,b)=>a-b)[list.length>>1].toString(16).padStart(2,'0')).join('');
    }
    // Sample both cheeks and the lower face, rejecting hair, lips and eyes.
    // The same robust face colour is used by the head, neck and limbs.
    const candidates=[[-.30,.64],[.30,.64],[-.25,.72],[.25,.72],[-.32,.56],[.32,.56]]
        .map(([x,y])=>sample(face.mid+face.size*x,neck*y,5)).filter(Boolean);
    const channels=candidates.map(c=>c.slice(1).match(/../g).map(v=>parseInt(v,16)))
        .filter(([r,g,b])=>r>g&&r>b&&r>35);
    const skin=channels.length?'#'+[0,1,2].map(i=>channels.map(c=>c[i]).sort((a,b)=>a-b)[channels.length>>1].toString(16).padStart(2,'0')).join(''):
        sample(face.mid-face.size*.26,.087,9)||sample(face.mid,neck*.34,5);
    // Anchor the eye sockets to the darkest bilateral band near mid-face.
    const rgb=c=>c?.slice(1).match(/../g)?.map(v=>parseInt(v,16));
    const luminance=c=>c ? .3*c[0]+.59*c[1]+.11*c[2] : 255;
    let eye=.5,darkest=Infinity;
    for(let i=40;i<=57;i++){
        const samples=[-1,1].map(side=>luminance(rgb(sample(face.mid+side*face.size*.18,neck*i/100,2))));
        const cost=Math.max(...samples)+Math.abs(i-49)*2;
        if(cost<darkest){darkest=cost;eye=i/100;}
    }
    const crown=sample(face.mid,.016,4),temple=sample(face.mid-face.size*.34,.035,4);
    const contrast=c=>c&&skin&&(luminance(rgb(c))<luminance(rgb(skin))*.74||
        Math.abs(rgb(c)[0]-rgb(c)[2])<Math.abs(rgb(skin)[0]-rgb(skin)[2])*.46);
    const hair=contrast(crown)?crown:contrast(temple)?temple:null;
    const fringe=!!hair&&!contrast(crown);
    // Average adjacent silhouette rows so one stray pixel cannot widen the jaw.
    const spanAt=t=>{
        const values=[-.018,0,.018].map(d=>line(neck*(t+d))?.size).filter(Boolean).sort((a,b)=>a-b);
        return (values[Math.floor(values.length/2)]||face.size)/face.size;
    };
    const jaw=Math.max(.68,Math.min(1.06,spanAt(.79)));
    const chin=Math.max(.53,Math.min(.91,spanAt(.87)));
    const temples=Math.max(.88,Math.min(1.08,spanAt(.39)));
    const cloth=sample(center,.32,20);
    const sole=line(.961);
    const shoes=sole?sample(sole.left+size*.032,.961,15):null;
    const regions={
        head:[face.mid,Math.min(face.size*.49,size*.059),0,neck],
        jersey:[center,Math.min(.118*size,body.size*.31),neck+.017,.445],
    };
    for(const side of [-1,1]){
        regions['shorts'+side]=[center+side*size*.063,.059*size,.457,.68];
        const foot=line(.965);
        if(foot)regions['shoe'+side]=[(side<0?foot.left:foot.right)-side*.046*size,.047*size,.91,.996];
    }
    return {skin,hair,fringe,eye,jaw,chin,temples,cloth,shoes,draw(ctx,part){
        const region=regions[part];
        if(!region)return;
        const [x,r,a,b]=region;
        ctx.drawImage(image,(x-r)*image.naturalWidth/width,(top+a*size)*image.naturalHeight/height,
            r*2*image.naturalWidth/width,(b-a)*size*image.naturalHeight/height,0,0,ctx.canvas.width,ctx.canvas.height);
    }};
}

// Each half of a wrap has its own projection. The rear never mirrors a face,
// a number or a crest. The outside edges blend into the shared material colour.
export function wrapTexture(part,base,figure,kit,hair) {
    const jersey=part==='jersey', shorts=part.startsWith('shorts');
    const outfit=kit&&(jersey||shorts);
    const w=jersey?384:part==='head'?320:192,h=jersey?512:shorts?320:part==='head'?400:128;
    const dest=surface(w*2,h);
    dest.fillStyle=base;dest.fillRect(0,0,2*w,h);
    for(const rear of [false,true]){
        const layer=surface(w,h);
        if(outfit){
            // Preview viewBox is 330 × 760 with garment centre (165, 380).
            const s=part.endsWith('-1')?-1:1;
            const x=jersey?165:165+s*(rear?-51:51);
            const radius=jersey?98:51;
            layer.drawImage(rear?kit.back:kit.front,2*(x-radius),jersey?164:878,
                radius*4,jersey?676:470,0,0,w,h);
        }else if(part==='head'){
            // Continuous scalp on both UV panels, feathered down to the nape.
            if(figure.hair){
                // Match both panels at the ears. Lower only the back hairline.
                for(let x=0;x<w;x++){
                    const centre=Math.max(0,1-(2*(x+.5)/w-1)**2);
                    const edge=.39+(rear?.27:-.17)*centre;
                    const shade=layer.createLinearGradient(0,0,0,h);
                    if(figure.fringe){shade.addColorStop(0,'transparent');shade.addColorStop(.21,hair);}
                    else shade.addColorStop(0,hair);
                    shade.addColorStop(edge-.045,hair);
                    shade.addColorStop(edge+.12,'transparent');
                    layer.fillStyle=shade;layer.fillRect(x,0,1,h);
                }
            }
            if(!rear){
                const face=surface(w,h);
                figure.draw(face,part);
                // Feather the outer cheeks and jaw into the skin material. The side
                // silhouette and occiput are geometry, not stretched image pixels.
                face.save();face.translate(.5*w,.505*h);face.scale(.46*w,.51*h);
                const mask=face.createRadialGradient(0,0,.49,0,0,1);
                mask.addColorStop(0,'black');mask.addColorStop(.97,'transparent');
                face.globalCompositeOperation='destination-in';
                face.fillStyle=mask;face.fillRect(-2,-2,4,4);face.restore();
                layer.drawImage(face.canvas,0,0);
            }
            dest.drawImage(layer.canvas,rear?w:0,0);
            continue;
        }else if(!rear)figure?.draw(layer,part);
        else continue;
        const fade=layer.createLinearGradient(0,0,w,0);
        const edge=outfit ? .035 : .14;
        for(const [x,color] of [[0,'transparent'],[edge,'black'],[1-edge,'black'],[1,'transparent']])fade.addColorStop(x,color);
        layer.globalCompositeOperation='destination-in';layer.fillStyle=fade;layer.fillRect(0,0,w,h);
        dest.drawImage(layer.canvas,rear?w:0,0);
    }
    const texture=new CanvasTexture(dest.canvas);
    texture.colorSpace=SRGBColorSpace;texture.anisotropy=4;
    return texture;
}

async function photo(url,signal){
    const response=await fetch(url,{signal,credentials:'same-origin',cache:'no-store'});
    if(!response.ok||!response.headers.get('Content-Type')?.startsWith('image/'))return null;
    const objectUrl=URL.createObjectURL(await response.blob());
    try{
        const image=new Image();image.src=objectUrl;await image.decode();
        return measureFigure(image);
    }finally{URL.revokeObjectURL(objectUrl);}
}

// Scope to the local game scene, not browser storage. Only cache explicitly
// versioned source images; no credentials, failed fetches or unversioned URLs.
export function createAppearanceCache(limit=6,load=photo){
    const entries=new Map();
    return {
        async photo(url,version,signal){
            if(!version)return load(url,signal);
            const key=JSON.stringify([url,version]);
            if(signal.aborted)return null;
            if(entries.has(key)){const value=entries.get(key);entries.delete(key);entries.set(key,value);return value;}
            const value=await load(url,signal);
            if(value&&!signal.aborted){entries.set(key,value);while(entries.size>limit)entries.delete(entries.keys().next().value);}
            return value;
        },
        clear(){entries.clear();}
    };
}
export async function loadAppearance(style,signal,cache=null){
    const [figure,kit,outfitFigure]=await Promise.all([
        style.image?(cache?cache.photo(style.image,style.generationId,signal):photo(style.image,signal)).catch(()=>null):null,
        style.kit?import('./court-uniform.js').then(m=>m.courtUniform(style.kit,signal,style.fixedNumber??(style.useKitNumber?null:style.gameNumber??null),style.court_number)).catch(()=>null):null,
        style.uniformImage?photo(style.uniformImage,signal).catch(()=>null):null,
    ]);
    return {figure,kit,outfitFigure};
}
