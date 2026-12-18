import {eventTime} from './public-date.js';
import * as T from 'three';
const V=(...xyz)=>new T.Vector3(...xyz);
export const MAX_PHYSICAL_LEAFLETS=10;
const PAGE_WIDTH=.21,PAGE_HEIGHT=.297;
export function leafletLines(item){
    return [item.title,item.time,item.court,item.text].filter(Boolean).map(String);
}
function wrap(ctx,text,width){
    const words=String(text).split(/\s+/),lines=[];let line='';
    for(const word of words){
        const next=line?line+' '+word:word;
        if(line&&ctx.measureText(next).width>width){lines.push(line);line=word;}else line=next;
        while(line.length>1&&ctx.measureText(line).width>width){
            let count=1;while(count<line.length&&ctx.measureText(line.slice(0,count+1)).width<=width)count++;
            lines.push(line.slice(0,count));line=line.slice(count);
        }
    }
    if(line)lines.push(line);return lines;
}
export function drawLeaflet(ctx,item){
    const w=512,h=724;
    ctx.fillStyle='#f8f6f0';ctx.fillRect(0,0,w,h);
    ctx.fillStyle='#21313f';ctx.fillRect(0,0,w,105);
    ctx.fillStyle='#ffffff';ctx.font='bold 34px system-ui, sans-serif';ctx.fillText('MSKBA',32,50);
    ctx.font='19px system-ui, sans-serif';ctx.fillText(item.kind==='event'?'МЕРОПРИЯТИЕ':'ИНФОРМАЦИЯ',32,83);
    ctx.fillStyle='#a55321';ctx.fillRect(32,128,64,5);
    ctx.fillStyle='#21313f';ctx.font='bold 38px system-ui, sans-serif';
    const title=wrap(ctx,item.title,448);let y=186;
    for(const line of title.slice(0,6)){ctx.fillText(line,32,y,448);y+=43;}
    if(title.length>6){ctx.fillText('…',32,y);y+=43;}
    ctx.font='25px system-ui, sans-serif';y+=12;
    if(item.time){ctx.fillText(eventTime(ctx,item,448),32,y,448);y+=43;}
    for(const value of [item.court,item.text].filter(Boolean)){
        for(const line of wrap(ctx,value,448)){
            if(y>h-65){ctx.fillText('…',32,674);return;}
            ctx.fillText(line,32,y,448);y+=31;
        }
        y+=12;
    }
}
function makeTexture(item,scale=1){
    const canvas=document.createElement('canvas');canvas.width=512*scale;canvas.height=724*scale;
    const ctx=canvas.getContext('2d');
    if(scale!==1)ctx.scale(scale,scale);
    drawLeaflet(ctx,item);
    const texture=new T.CanvasTexture(canvas);texture.colorSpace=T.SRGBColorSpace;return texture;
}
export function addCourtLeaflets(table,cfg,textureSet){
    const items=cfg.informationTable?.leaflets??[];
    if(!table||!items.length)return [];
    const sign=cfg.informationTable.wall.endsWith('_1')?1:-1,center=table.userData.informationTable.center;
    const sheets=[],count=Math.min(items.length,MAX_PHYSICAL_LEAFLETS);
    // With a laptop, leave the central keyboard and hinge clear. Five
    // stacks fit on each side in two columns and up to three rows.
    const desk=!!table.userData.informationTable.statistic;
    const scalePaper=desk?(count>8?.64:count>4?.91:1):1;
    const columns=count<=5?count:Math.ceil(count/2),top=.745+.065/2;
    // Paper edges share one draw call. Only the upper sheet participates in picking.
    const layers=6,edges=new T.InstancedMesh(new T.BoxGeometry(1,1,1),
        new T.MeshStandardMaterial({roughness:1}),count*layers);
    edges.name='court-leaflet-edges';table.add(edges);
    const page=new T.PlaneGeometry(PAGE_WIDTH,PAGE_HEIGHT);
    for(const [i,item] of items.slice(0,count).entries()){
        const row=Math.floor(i/columns),n=Math.min(columns,count-row*columns);
        const slot=Math.floor(i/2),side=i%2?1:-1;
        const x=desk?center+side*(count<=2?.42:count<=8?.327+.225*(slot%2):.31+.20*(slot%2)):center+(i%columns-(n-1)/2)*(n>4?.255:.29);
        const z=desk?-sign*(count<=4?1.23:count<=8?1.34-Math.floor(slot/2)*.30:1.393-Math.floor(slot/2)*.201):-sign*(count<=5?1.25:1.19+(row===0?.154:-.154));
        const height=.032+.005*((i*2+1)%4),thickness=height/layers;
        for(let j=0;j<layers;j++){
            const index=i*layers+j;
            edges.setMatrixAt(index,new T.Matrix4().makeScale(PAGE_WIDTH*scalePaper,thickness,PAGE_HEIGHT*scalePaper)
                .setPosition(x+.0015*Math.sin(index*2),top+(j+.5)*thickness,z+.001*Math.cos(index)));
            edges.setColorAt(index,new T.Color(j%2?'#faf8f0':'#dedbd2'));
        }
        const scale=count>4?.5:1,map=makeTexture(item,scale);textureSet.add(map);
        const mesh=new T.Mesh(page,new T.MeshBasicMaterial({map,side:T.DoubleSide,toneMapped:false}));
        mesh.scale.setScalar(scalePaper);mesh.name='court-leaflet';mesh.position.set(x,top+height+.0006,z);
        mesh.rotation.set(-Math.PI/2,0,(sign===1?Math.PI:0)+(count<=5?.024:.008)*(i%2?1:-1));
        const copy=mesh.clone();copy.name='court-leaflet-copy';copy.visible=false;
        copy.position.x+=.001;copy.position.y-=.0003;copy.rotation.z=sign===1?Math.PI:0;
        table.add(mesh,copy);mesh.updateWorldMatrix(true,false);
        const point=mesh.getWorldPosition(V()),box=new T.Box3().setFromObject(mesh);
        const padding=count<=5?.016:.002;
        box.expandByVector(V(padding,.012,padding));
        const edge=mesh.localToWorld(V(0,-PAGE_HEIGHT/2,0));
        sheets.push({item,items,mesh,copy,point,edge,box,scale});
    }
    // Runtime references are not serialized into the public configuration.
    table.courtLeaflets=sheets;
    return sheets;
}
export function aimedLeaflet(sheets,ray,feet){
    let best=null,depth=Infinity;
    for(const sheet of sheets??[]){
        if(!sheet.mesh.visible||Math.hypot(sheet.edge.x-feet.x,sheet.edge.z-feet.z)>1.30)continue;
        const hit=ray.intersectBox(sheet.box,V());
        if(hit){const distance=hit.distanceToSquared(ray.origin);if(distance<depth){best=sheet;depth=distance;}}
    }
    return best;
}
const smooth=t=>T.MathUtils.smoothstep(t,0,1);
export function createLeafletReader(stage,scene,request,finish){
    let state=null;
    const exitButton=stage.closest?.('[data-public-court-scene]')?.querySelector('[data-public-scene-expand]');
    function putBack(event){
        if(!state)return;
        event.preventDefault();
        event.stopImmediatePropagation();
        finish();
    }
    const panel=document.createElement('section');panel.className='court-leaflet-reader';panel.hidden=true;panel.setAttribute('aria-label','Чтение листовки');stage.append(panel);
    const node=(tag,text,parent=panel)=>{const el=document.createElement(tag);el.textContent=text;parent.append(el);return el;};
    function render(){
        panel.replaceChildren();
        const header=node('div','');header.className='court-statistic-header';node('strong',state.item.title,header);
        const done=node('button','Положить',header);done.type='button';done.addEventListener('click',finish);
        for(const text of leafletLines(state.item).slice(1))node('p',text);
        if(state.sheet.items.length>1){
            const select=node('select','');select.setAttribute('aria-label','Выбрать листовку');
            for(const item of state.sheet.items){const option=node('option',item.title+(item.time?' · '+item.time:''),select);option.value=item.id;}
            select.value=state.item.id;
            select.addEventListener('change',()=>{const item=state.sheet.items.find(i=>i.id===select.value);if(!item)return;
                state.item=item;state.extra?.dispose();state.extra=item===state.sheet.item&&state.sheet.scale===1?null:makeTexture(item);
                state.mesh.material.map=state.extra??state.sheet.mesh.material.map;state.mesh.material.needsUpdate=true;render();request();
            });
        }
    }
    function open(sheet,player){
        if(state||!sheet?.mesh.visible||!player||player.carrying||player.locked||player.jumping)return false;
        const dir=sheet.edge.clone().sub(player.feet).setY(0);
        if(dir.length()>1.30||dir.length()<.05)return false;
        dir.normalize();player.stop();player.faceLeaflet(dir);
        const extra=sheet.scale<1?makeTexture(sheet.item):null;
        const mesh=new T.Mesh(sheet.mesh.geometry,new T.MeshBasicMaterial({map:extra??sheet.mesh.material.map,side:T.DoubleSide,toneMapped:false}));
        mesh.name='court-held-leaflet';mesh.visible=false;scene.add(mesh);
        state={sheet,player,dir,mesh,item:sheet.item,time:0,extra,target:sheet.edge.clone(),cameraDrop:0};
        if(exitButton){
            state.exitLabel=exitButton.getAttribute('aria-label');
            exitButton.setAttribute('aria-label','Положить листовку');
            exitButton.addEventListener('click',putBack,{capture:true});
        }
        panel.hidden=false;render();request();return true;
    }
    function tick(dt){
        if(!state)return false;
        const s=state;s.time=Math.min(1.05,s.time+Math.min(.1,Math.max(0,dt)));
        const raise=smooth((s.time-.38)/.67),reach=smooth(s.time/.28);
        const target=s.player.feet.clone().addScaledVector(s.dir,.46).addScaledVector(V(s.dir.z,0,-s.dir.x),.10).setY(s.player.height*.79);
        s.target.copy(s.sheet.edge).lerp(target,raise);
        s.cameraDrop=.35*reach*(1-raise);
        s.player.setLeafletPose({point:s.target.clone(),weight:reach,lift:raise,bend:.82*reach*(1-raise)});
        if(s.time>=.38&&!s.mesh.visible){s.sheet.mesh.visible=false;s.sheet.copy.visible=true;s.mesh.visible=true;}
        return true;
    }
    const corner=V();
    function present(camera){
        if(!state||!state.mesh.visible)return;
        const grip=state.player.leafletGrip();
        if(!grip)return;
        const mesh=state.mesh;
        // The entire page follows the solved pinch frame, not the camera.
        // Hold the lower left corner, so the palm and fingers sit behind
        // the page and the thumb alone crosses the face.
        mesh.quaternion.setFromRotationMatrix(new T.Matrix4().makeBasis(grip.right,grip.up,grip.normal));
        mesh.position.copy(grip.point)
            .addScaledVector(grip.right,PAGE_WIDTH/2-.050)
            .addScaledVector(grip.up,PAGE_HEIGHT/2-.070);
        mesh.updateMatrixWorld(true);
        // Pan only the reading camera. Keep the solved hand and sheet together.
        if(camera.aspect<1 && state.time>.38){
            let left=Infinity,right=-Infinity;
            for(let i=0;i<4;i++){
                corner.set(((i & 1) ? .5 : -.5)*PAGE_WIDTH,((i & 2) ? .5 : -.5)*PAGE_HEIGHT,0)
                    .applyMatrix4(mesh.matrixWorld).applyMatrix4(camera.matrixWorldInverse);
                if(corner.z>=-camera.near)return;
                const angle=Math.atan2(corner.x,-corner.z);
                left=Math.min(left,angle);right=Math.max(right,angle);
            }
            const halfView=Math.atan(1/camera.projectionMatrix.elements[0]);
            const pan=Math.max(0,right-halfView-.05*(right-left));
            camera.rotateY(-pan*smooth((state.time-.38)/.67));
            camera.updateMatrixWorld();
        }
    }
    function close(){
        if(!state)return false;
        const s=state;state=null;s.player.setLeafletPose(null);s.sheet.copy.visible=false;s.sheet.mesh.visible=true;
        if(exitButton){
            exitButton.removeEventListener('click',putBack,{capture:true});
            if(s.exitLabel===null)exitButton.removeAttribute('aria-label');
            else exitButton.setAttribute('aria-label',s.exitLabel);
        }
        scene.remove(s.mesh);s.extra?.dispose();s.mesh.material.dispose();
        panel.hidden=true;panel.replaceChildren();request();return true;
    }
    return {open,tick,present,close,get active(){return !!state;},get cameraDrop(){return state?.cameraDrop??0;},
        get lookTarget(){return state?.target.clone().add(V(0,.10,0))??null;},
        dispose(){close();panel.remove();}};
}
