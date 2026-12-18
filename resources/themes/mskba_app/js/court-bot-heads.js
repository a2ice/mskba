// Motion Lab presets, adapted from MakeHuman Community hm08 and system assets (CC0).
// https://static.makehumancommunity.org/assets/assetpacks/makehuman_system_assets.html
import {Color,Float32BufferAttribute,Matrix4,Quaternion,Vector3,Raycaster} from 'three';
import {GLTFLoader} from 'three/addons/loaders/GLTFLoader.js';

const cache=new Map();
// Shared relative morph offsets; only influence and timer are per character.
const blinkShapes=new Map();
function blinkShape(id,mesh,eyes){
    const key=id+':'+mesh.name;
    if(blinkShapes.has(key))return blinkShapes.get(key);
    const p=mesh.geometry.attributes.position,e=eyes.geometry.attributes.position;
    const offsets=new Float32Array(p.count*3);
    const bounds=[-1,1].map(side=>{
        let minX=Infinity,maxX=-Infinity,minY=Infinity,maxY=-Infinity;
        for(let i=0;i<e.count;i++)if(e.getX(i)*side>0){
            const x=Math.abs(e.getX(i)),y=e.getY(i);
            minX=Math.min(minX,x);maxX=Math.max(maxX,x);minY=Math.min(minY,y);maxY=Math.max(maxY,y);
        }
        return {x:(minX+maxX)/2,y:(minY+maxY)/2,w:(maxX-minX)/2};
    });
    const smooth=x=>{x=Math.max(0,Math.min(1,x));return x*x*(3-2*x);};
    for(let i=0;i<p.count;i++){
        const x=p.getX(i),y=p.getY(i),z=p.getZ(i),b=bounds[x<0?0:1];
        const dx=Math.abs(Math.abs(x)-b.x),dy=y-b.y;
        const horizontal=smooth((b.w+.008-dx)/.008);
        const front=smooth((z-.086)/.009);
        const upper=dy>=0;
        const vertical=smooth((.026-Math.abs(dy))/.013);
        const movement=upper?-.009:.0035;
        offsets[i*3+1]=movement*horizontal*front*vertical;
        offsets[i*3+2]=.002*horizontal*front*vertical;
    }
    const attr=new Float32BufferAttribute(offsets,3);
    blinkShapes.set(key,attr);return attr;
}
function attachBlink(id,skin,lashes,eyes){
    lashes.geometry=lashes.geometry.clone();
    for(const mesh of [skin,lashes]){
        mesh.geometry.morphTargetsRelative=true;
        mesh.geometry.morphAttributes.position=[blinkShape(id,mesh,eyes)];
        mesh.updateMorphTargets();
    }
    let next=performance.now()+2000+Math.random()*4000,start=-1,duration=160,double=false;
    return (expression,active)=>{
        const now=performance.now();
        if(!active){start=-1;next=now+2000+Math.random()*4000;}
        else if(start<0&&now>=next){start=now;duration=120+Math.random()*80;}
        let value=0;
        if(start>=0){
            const t=(now-start)/duration;
            if(t>=1){
                start=-1;
                if(!double&&Math.random()<.18){double=true;next=now+100+Math.random()*400;}
                else{double=false;next=now+(expression==='neutral'?2000+Math.random()*4000:500+Math.random()*1000);}
            }else value=t<.4?Math.sin(t/.4*Math.PI/2):Math.cos((t-.4)/.6*Math.PI/2);
        }
        skin.morphTargetInfluences[0]=lashes.morphTargetInfluences[0]=value;
    };
}
function load(id){
    if(!cache.has(id)){
        const url=new URL(`./bot-heads/${id}.glb`,import.meta.url);
        const pending=new GLTFLoader().loadAsync(url.href).then(({scene})=>{
            scene.traverse(node=>{
                if(!node.isMesh)return;
                const mat=node.material;
                mat.map.anisotropy=4;
                if(node.name==='brows'||node.name==='lashes'){
                    mat.transparent=true;mat.depthWrite=false;mat.alphaTest=.04;
                    mat.opacity=node.name==='brows' ? .78 : .7;
                }
                if(node.name==='eyes')mat.roughness=.28;
                if(node.name==='hair'){
                    mat.alphaToCoverage=true;mat.alphaTest=.19;mat.roughness=.9;
                    if(id==='forward'){
                        mat.roughness=.98;mat.bumpMap=mat.map;mat.bumpScale=.0006;
                    }
                }
            });
            return scene;
        }).catch(error=>{cache.delete(id);throw error;});
        cache.set(id,pending);
    }
    return cache.get(id);
}

// Tint the existing skin surface, keeping lips and the nostrils clear.
function facialHair(geometry,kind,hair){
    const p=geometry.attributes.position,colors=new Float32Array(3*p.count);
    const smooth=x=>{x=Math.min(1,Math.max(0,x));return x*x*(3-2*x);};
    const tint=new Color(hair).multiplyScalar(1.4);
    for(let i=0;i<p.count;i++){
        const x=Math.abs(p.getX(i)),y=p.getY(i),z=p.getZ(i);
        const lip=smooth((y-.044)/.006)*smooth((.066-y-.31*x)/.006)*smooth((.034-x)/.006);
        const jaw=smooth((.023+.68*x-y)/.014)*smooth((y+.013)/.014)*smooth((z-.012)/.037);
        const chin=jaw*smooth((.03-x)/.009);
        const mask=kind==='mustache'?lip:kind==='goatee'?Math.max(lip,chin):kind==='full_beard'?Math.max(lip,jaw):.55*jaw;
        const amount=mask*smooth((z-.03)/.025)*.85;
        colors.set([1-amount*(1-tint.r),1-amount*(1-tint.g),1-amount*(1-tint.b)],i*3);
    }
    geometry.setAttribute('color',new Float32BufferAttribute(colors,3));
}

export async function createBotHead(pivot,style,skinColor,hairColor){
    const female=style.gender==='female',cut=style.hairstyle;
    const id=female ? (Number(style.faceVariant)===2?'custom-001-bangs':Number(style.faceVariant)===1?'point':'wing') :
        cut==='male_curls'||(!cut&&style.skin_tone==='deep') ? 'forward' :
        style.faceVariant===1 ? 'center' : 'guard';
    const asset=(await load(id)).clone(true);
    asset.name='court-bot-head';
    const skin=asset.getObjectByName('skin');
    const hairId=female?(cut==='female_bangs'?'custom-001-bangs':cut==='female_short'?'point':'wing'):id;
    let fittedHair=false;
    let hair=asset.getObjectByName('hair');
    if(hairId!==id){
        const source=await load(hairId);
        source.updateMatrixWorld(true);asset.updateMatrixWorld(true);
        const donor=source.getObjectByName('hair'),parent=hair.parent;
        const matrix=new Matrix4().copy(parent.matrixWorld).invert().multiply(donor.matrixWorld);
        hair.removeFromParent();hair=donor.clone();parent.add(hair);
        matrix.decompose(hair.position,hair.quaternion,hair.scale);
        asset.updateMatrixWorld(true);
        // Fit the scalp portion to the selected head, leaving hanging strands intact.
        hair.geometry=hair.geometry.clone();fittedHair=true;
        const positions=hair.geometry.attributes.position;
        const donorSkin=source.getObjectByName('skin');
        const center=new Vector3(0,.125,0),point=new Vector3(),direction=new Vector3();
        const inverse=hair.matrixWorld.clone().invert(),ray=new Raycaster();
        for(let i=0;i<positions.count;i++){
            point.fromBufferAttribute(positions,i).applyMatrix4(hair.matrixWorld);
            if(point.y<.115)continue;
            direction.copy(point).sub(center);
            const radius=direction.length();if(radius<.025||radius>.19)continue;
            direction.normalize();
            ray.set(center.clone().addScaledVector(direction,.35),direction.clone().negate());
            const target=ray.intersectObject(skin,false)[0],original=ray.intersectObject(donorSkin,false)[0];
            if(!target||!original)continue;
            const targetRadius=.35-target.distance,originalRadius=.35-original.distance;
            const weight=Math.min(1,Math.max(0,(point.y-.115)/.035));
            const delta=Math.max(0,targetRadius-originalRadius,targetRadius+.003-radius)*weight;
            if(delta>0){point.addScaledVector(direction,delta).applyMatrix4(inverse);positions.setXYZ(i,point.x,point.y,point.z);}
        }
        positions.needsUpdate=true;hair.geometry.computeVertexNormals();hair.geometry.computeBoundingSphere();
    }
    // Only the neck deforms. Share the immutable geometry and texture maps.
    skin.geometry=skin.geometry.clone();skin.material=skin.material.clone();
    const base=new Color({guard:'#e2a987',forward:'#513526',wing:'#d7a886',center:'#cfa285',point:'#d8aa8e','custom-001-bangs':'#c99a72'}[id]);
    const tone=new Color(skinColor);
    skin.material.color.setRGB(tone.r/base.r,tone.g/base.g,tone.b/base.b);
    if(!female&&style.facial_hair&&style.facial_hair!=='none'){
        facialHair(skin.geometry,style.facial_hair,hairColor);skin.material.vertexColors=true;
    }
    hair.material=hair.material.clone();
    hair.visible=cut!=='male_bald';
    const privateHair=fittedHair||cut==='male_buzz'||(hair.visible&&['cap','santa'].includes(style.headwear));
    if(privateHair&&!fittedHair)hair.geometry=hair.geometry.clone();
    if(cut==='male_buzz'){
        const g=hair.geometry,p=g.attributes.position;
        for(let i=0;i<p.count;i++){
            const y=p.getY(i);
            if(y>.215)p.setY(i,.215+(y-.215)*.64);
        }
        g.computeVertexNormals();hair.geometry=g;
    }
    if(style.hair_color){
        const c=new Color(hairColor);
        if(hairId==='custom-001-bangs')hair.material.color.copy(c).multiplyScalar(12).addScalar(.35);
        else if(hairId==='point')hair.material.color.copy(c).multiplyScalar(2.2);
        else{
            const k=female?4:18;
            hair.material.color.setRGB(.24+k*c.r,.24+k*c.g,.24+k*c.b);
        }
    }
    const collar=bindCollar(asset,pivot);
    const brows=asset.getObjectByName('brows');
    const pos=skin.geometry.attributes.position,mouth=[];
    for(let i=0;i<pos.count;i++){
        const x=pos.getX(i),y=pos.getY(i);
        if(pos.getZ(i)>.07&&y>.012&&y<.082&&Math.abs(x)<.055){
            const weight=Math.exp(-(((y-.045)/.018)**2+(x/.042)**2));
            mouth.push({i,y,weight,edge:Math.min(1,Math.abs(x)/.03)});
        }
    }
    const lashes=asset.getObjectByName('lashes'),eyes=asset.getObjectByName('eyes');
    const blink=attachBlink(id,skin,lashes,eyes);
    let previous='neutral';
    function update(expression='neutral',active=true){
        collar();blink(expression,active);
        if(expression===previous)return;
        previous=expression;
        const smile=['smile','wink','grin'].includes(expression);
        brows.position.y=expression==='surprise' ? .006 : ['angry','serious'].includes(expression) ? -.003 : 0;
        for(const {i,y,weight,edge} of mouth){
            const dy=smile ? .012*edge : expression==='sad' ? -.009*edge : expression==='surprise' ? -.005*(1-edge) : 0;
            pos.setY(i,y+weight*dy);
        }
        pos.needsUpdate=true;
    }
    return {asset,update,dispose(){
        asset.removeFromParent();lashes.geometry.dispose();skin.geometry.dispose();skin.material.dispose();hair.material.dispose();
        if(privateHair)hair.geometry.dispose();
    }};
}
// Hold the bottom of the new neck in torso space while the jaw tracks the head.
// Cache rest values once; the same loaded scene can be reused after a bot swap.
const collars=new WeakMap();
function bindCollar(asset,pivot){
  const {position,normal}=asset.getObjectByName('skin').geometry.attributes;
  if(!collars.has(asset)){
    const rest=[];
    for(let i=0;i<position.count;i++){
      const point=new Vector3().fromBufferAttribute(position,i);
      if(point.y>=-.015)continue;
      const t=Math.min(1,(-point.y-.015)/.043);
      rest.push({i,point,n:new Vector3().fromBufferAttribute(normal,i),weight:t*t*(3-2*t)});
    }
    collars.set(asset,rest);
  }
  const rest=collars.get(asset),inverse=new Matrix4(),v=new Vector3();
  const axis=new Vector3(0,0,-.026),rotation=new Quaternion(),last=new Matrix4();
  return ()=>{
    pivot.updateMatrix();
    if(last.equals(pivot.matrix))return;
    last.copy(pivot.matrix);inverse.copy(pivot.matrix).invert();
    // The spine is behind the face origin. Rotate about it rather than
    // dragging the back of the neck sideways when the athlete looks around.
    asset.position.copy(axis).applyQuaternion(rotation.copy(pivot.quaternion).invert()).sub(axis);
    for(const {i,point,n,weight} of rest){
      rotation.identity().slerp(pivot.quaternion,1-weight);
      v.copy(point).sub(axis).applyQuaternion(rotation).add(axis).add(pivot.position)
        .applyMatrix4(inverse).sub(asset.position);
      position.setXYZ(i,v.x,v.y,v.z);
      v.copy(n).applyQuaternion(rotation).transformDirection(inverse);
      normal.setXYZ(i,v.x,v.y,v.z);
    }
    position.needsUpdate=normal.needsUpdate=true;
  };
}
