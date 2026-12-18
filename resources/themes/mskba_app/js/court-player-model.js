import {outfit,kitColors} from './court-outfit.js';
import {femaleTorsoRows,femaleChestOffset} from './court-team-roster.js';
import {twoStepFoot,FIRST_CONTACT,SECOND_CONTACT} from './court-two-step.js';
import {warmupHop,fatigueWeight,headRoll} from './court-warmup-extra.js';
// Orthographic or perspective. Local +Z is forward, units are metres.
import * as T from "three";
import {wrapTexture} from './court-appearance.js';
import {mergeRigidParts} from './court-graphics.js';

const V = (...xyz) => new T.Vector3(...xyz),
  up = V(0, 1, 0),
  tau = Math.PI * 2;
// Distances in unscaled model metres, phase in full left/right cycles.
export const strideLength = run => 1.34 + .82 * run;
export const supportPhase = .35;
import {faceShape,refineHead} from './court-face.js';

export function createPlayer(number,trim,style={},assets={},graphics=false,request=()=>{}) {
  const {figure,kit,outfitFigure,fit}=assets;
  const shape=faceShape(fit,figure);
  const skin=figure?.skin||({porcelain:'#f3d4c2',light:'#e6b494',warm:'#bc7956',tan:'#ae6740',brown:'#86462e',deep:'#512b21'}[style.skin_tone]||'#9c5336');
  const hair=figure?.hair||({black:'#1f1b1b',dark_brown:'#39261e',brown:'#67402c',blond:'#c89c68',ginger:'#a7502d',gray:'#b0adb0'}[style.hair_color]||'#201c22');
  const wear=outfit(style);
  const cloth=wear.color||kit?.primary||outfitFigure?.cloth||figure?.cloth||kitColors[style.uniform_kit]||['#172842','#2455ab','#16734c','#9c3546'][number-1]||'#172842';

  const white='#f7f4e9';
  const shoes=figure?.shoes||({black:'#191a20',gray:'#888d94',blue:'#2552b5',red:'#c32928',green:'#16734c',orange:'#dc651e',yellow:'#f8be1b',multicolor:'#6659d1'}[style.shoes]||white);
  const accessories=style.attributes||[];
  // A raster teammate outfit contains the owner's baked-in number. Use its
  // sampled colours, not its lettering, when no editable kit exists.
  const dressed=!wear.color&&!!(kit||figure||outfitFigure&&!style.gameNumber);
  trim=kit?.trim||trim;
  const root = new T.Group(),
    materials = new Map();
  function add(parent, obj, x = 0, y = 0, z = 0) {
    parent.add(obj);
    obj.position.set(x, y, z);
    return obj;
  }
  function mesh(parent, g, color, ...xyz) {
    if (!materials.has(color))
      materials.set(
        color,
        new T.MeshStandardMaterial({
          color,
          roughness: 0.82,
          side: T.DoubleSide,
        }),
      );
    return add(parent, new T.Mesh(g, materials.get(color)), ...xyz);
  }
  const sphere = new T.SphereGeometry(1, 12, 8);
  function oval(parent, color, x, y, z, w, h, d) {
    const o = mesh(parent, sphere, color, x, y, z);
    o.scale.set(w, h, d);
    return o;
  }
  // Elliptical sections [height, half width, half depth, forward offset].
  function form(parent, color, rows, part=null, torso=false,detail={}) {
    if(torso&&style.gender==='female')rows=femaleTorsoRows(rows);
    const pos = [],
      idx = [],
      N = detail.segments??(part==='head' ? 72 : part ? 32 : 16);
    if(part==='head'&&detail.refine!==false)rows=refineHead(rows);
    for (let [j, [y, w, d, z = 0]] of rows.entries()) {
      for (let i = 0; i < N; i++) {
        const a = (tau * i) / N;
        const temple=part==='head'?1+((figure?.temples??1)-1)*.65*Math.exp(-(((y-.14)/.047)**2)):1;
        const x=(part==='head'?shape.width(y,w):w)*temple*Math.sin(a);
        const front=Math.cos(a);
        let depth=z+d*front;
        if(torso&&style.gender==='female')depth+=femaleChestOffset(y,x,front,style.chest_volume);
        if(part==='head'&&front<0){
          depth-=.012*front*front*Math.exp(-(((y-.117)/.065)**2));
        }
        if(part==='head'&&front>0)depth+=shape.depth(x,y,front);
        // Let the jaw project in front while the occiput flows into the nape.
        if(part==='head'&&y>=-.003&&y<.064){
          const nape=T.MathUtils.smoothstep(-front,-.39,.83);
          const f=T.MathUtils.smoothstep(y,-.003,.074);
          depth=T.MathUtils.lerp(depth,-.019+.061*front,nape*(1-f));
          pos.push(T.MathUtils.lerp(x,.061*Math.sin(a),nape*(1-f)),y,depth);
        }else pos.push(x,y,depth);
        const m = j * N + i,
          n = j * N + ((i + 1) % N);
        if (j) idx.push(m - N, n - N, m, m, n - N, n);
      }
    }
    // Separate cap normals prevent a dark fan at the hem and the neck.
    const bottom=pos.length/3,top=bottom+N;
    pos.push(...pos.slice(0,3*N),...pos.slice(-3*N));
    for(let i=1;i<N-1;i++)
      idx.push(bottom,bottom+i+1,bottom+i,top,top+i,top+i+1);
    const g = new T.BufferGeometry();
    g.setAttribute("position", new T.Float32BufferAttribute(pos, 3));
    g.setIndex(idx);
    g.computeVertexNormals();
    if(!part||part==='head'&&!figure)return detail.material?add(parent,new T.Mesh(g,detail.material)):mesh(parent,g,color);
    // Duplicate UV seams only after smoothing normals. The same vertices on
    // either side of the silhouette must sample different panels.
    const wrap=g.toNonIndexed(),uv=[];
    const min=part==='head'?-.003:rows[0][0],height=rows[rows.length-1][0]-min;
    const radius=part==='head'?.092:Math.max(...rows.map(row=>row[1]));
    for(let i=0;i<idx.length;i+=3){
      const rear=idx.slice(i,i+3).reduce((sum,n)=>sum+Math.cos(tau*n/N),0)<0;
      for(const index of idx.slice(i,i+3)){
        // Keep the temple inside its own UV panel even on a wide skull.
        const x=part==='head'?T.MathUtils.clamp(pos[index*3]/radius,-1,1):pos[index*3]/radius;
        if(part==='head'&&!rear){
          const [u,v]=shape.uv(pos[index*3],pos[index*3+1]);
          const seam=1-T.MathUtils.smoothstep(Math.cos(tau*index/N),0,.54);
          uv.push(T.MathUtils.lerp(u,x<0?.003:.997,seam)*.5,T.MathUtils.lerp(v,(pos[index*3+1]-min)/height,seam));
        }else{
          const lateral=part==='head'?Math.sin(tau*index/N):x;
          uv.push((rear? .75 : .25)+(rear?-1:1)*lateral*.248,(pos[index*3+1]-min)/height);
        }
      }
    }
    wrap.setAttribute('uv',new T.Float32BufferAttribute(uv,2));
    g.dispose();
    const material=detail.material??new T.MeshStandardMaterial({map:wrapTexture(part,color,part==='jersey'||part.startsWith('shorts')?(style.uniformImage&&style.gameNumber&&!kit&&(part==='jersey'||part.startsWith('shorts'))?null:outfitFigure||figure):figure,kit,hair),roughness:.84,side:T.DoubleSide});
    return add(parent,new T.Mesh(wrap,material));
  }
  const body = add(root, new T.Group());
  const torsoRows=[
    [0.025, 0.176, 0.129],
    [0.06, 0.169, 0.124],
    [0.1, 0.174, 0.132],
    [0.16, 0.155, 0.112],
    [0.26, 0.17, 0.12],
    [0.4, 0.212, 0.143, 0.01],
    [0.467, 0.213, 0.136, 0.01],
    [0.505, 0.207, 0.121],
    [0.529, 0.183, 0.109],
    [0.55, 0.137, 0.095],
    [0.566, 0.076, 0.073],
  ];
  for(const row of torsoRows){
    const ease=(wear.loose?.029:wear.tee?.008:wear.shirt==='under'?.004:0)*Math.min(1,(.566-row[0])/.22);
    row[1]+=ease;row[2]+=ease*.78;row[3]??=0;
    if(wear.loose&&row[0]<.11)row[0]-=.032;
  }
  const jerseyArt=!wear.tee&&dressed&&(!!kit||wear.number==='auto');
  form(body,wear.tee?wear.fabric:cloth,torsoRows,jerseyArt?'jersey':null,true).name='court-top';
  // Overlapping waistband bridges the independent hip and torso rotations.
  form(body,cloth,[[-.103,.153,.095],[-.046,.179,.118],[.016,.186,.134],[.063,.17,.126]]);
  form(body,cloth,[[.032,.191,.139],[.053,.188,.139],[.066,.181,.136]]);
  if(wear.shirt!=='jersey')form(body,wear.fabric,[[.547,.148,.105],[.561,.11,.089],[.574,.078,.075]]);
  else if(!jerseyArt)form(body, white, [
    [0.543, 0.152, 0.1],
    [0.552, 0.14, 0.098],
    [0.568, 0.08, 0.075],
  ]);
  const useBotHead=style.botHead===true&&!figure&&!fit&&!style.image&&!style.faceInputs&&!style.portrait;
  const neck=!figure&&form(body, skin, [
    [.533,.112,.082], [.561,.079,.073], [.579,.071,.066],
    [.613,.062,.062], [.652,.061,.065], [.681,.066,.071], [.703,.06,.062],
  ]);
  const head = add(body, new T.Group(), 0, .619, .019);
  // Group the procedural face separately so headwear stays on the animated pivot.
  const fallback=useBotHead?new T.Group():null;
  let botHead=null,released=false,headLoading=false,headTimer=null;
  const faceMode=useBotHead?style.faceMode:null;
  const wantsHead=()=>faceMode?.enabled!==false;
  function refreshHead(){
    if(released)return;
    if(!wantsHead()||botHead){syncHead();return;}
    if(headLoading)return;
    headLoading=true;
    // A failed asset must not trap the visitor on the loading screen. Ignore
    // late arrivals after timeout rather than swapping faces mid-frame.
    function fail(error){
      if(released||!headLoading)return;
      clearTimeout(headTimer);headLoading=false;
      console.warn('Court bot face unavailable',error);request();
    }
    headTimer=setTimeout(()=>fail('timeout'),20000);
    import('./court-bot-heads.js').then(m=>m.createBotHead(head,style,skin,hair)).then(detail=>{
      if(released||!headLoading){detail.dispose();return;}
      clearTimeout(headTimer);headLoading=false;
      const skinMesh=detail.asset.getObjectByName('skin');
      if(skinMesh&&hat.children.length){
        skinMesh.updateWorldMatrix(true,false);
        const points=skinMesh.geometry.attributes.position,v=V(),band=new T.Box3();
        let crown=-Infinity;
        for(let i=0;i<points.count;i++)crown=Math.max(crown,v.fromBufferAttribute(points,i).applyMatrix4(skinMesh.matrixWorld).y);
        for(let i=0;i<points.count;i++){
          v.fromBufferAttribute(points,i).applyMatrix4(skinMesh.matrixWorld);
          if(v.y>=crown-.087&&v.y<=crown-.045)band.expandByPoint(v);
        }
        if(!band.isEmpty()){
          const size=band.getSize(V()),center=band.getCenter(V());
          const x=T.MathUtils.clamp(size.x/.19,.65,1.2),z=T.MathUtils.clamp(size.z/.235,.65,1.2),y=Math.sqrt(x*z);
          const locks=detail.asset.getObjectByName('hair');
          const santa=style.headwear==='santa',tilt=santa?-.13:0;
          const rotation=new T.Quaternion().setFromAxisAngle(up.clone().set(1,0,0),tilt);
          const geometry=locks?.visible&&(santa||style.headwear==='cap')?locks.geometry:null;
          const strands=geometry?.attributes.position;
          let total=0,count=0;
          locks?.updateWorldMatrix(true,false);
          // Толщина волос по верхнему поясу головы. Хвост ниже края не влияет на размер.
          for(let i=0;i<(strands?.count??0);i++){
            v.fromBufferAttribute(strands,i).applyMatrix4(locks.matrixWorld);
            if(v.y<crown-.085*y)continue;
            const r=Math.hypot((v.x-center.x)/(.095*x),(v.z-center.z)/(.1175*z),Math.max(0,v.y-crown+.074*y)/(.083*y));
            total+=T.MathUtils.clamp(r-1,0,.45);count++;
          }
          const ease=1+Math.min(.085,.38*total/Math.max(1,count));
          const scale=V(x*ease,y*(1+(ease-1)*.55),z*ease);
          const offset=V(center.x,crown-(santa?.097:.089)*y,center.z).sub(V(0,santa?.136:.146,-.006).multiply(scale).applyQuaternion(rotation));
          detail.hatFit={scale,offset,tilt};
          if(strands){
            const local=new T.Matrix4().compose(offset,rotation,scale).invert().multiply(locks.matrixWorld);
            const back=local.clone().invert();
            for(let i=0;i<strands.count;i++){
              v.fromBufferAttribute(strands,i).applyMatrix4(local);
              const rim=santa?.136:.146;
              if(v.y<rim-.012)continue;
              const weight=T.MathUtils.smoothstep(v.y,rim-.012,rim+.004);
              const r=Math.hypot(v.x/.099,(v.z+.006)/.124,Math.max(0,v.y-.164)/.079);
              if(r<=1)continue;
              v.sub(V(0,.164,-.006)).multiplyScalar(1-weight+weight/r).add(V(0,.164,-.006)).applyMatrix4(back);
              strands.setXYZ(i,v.x,v.y,v.z);
            }
            strands.needsUpdate=true;geometry.computeVertexNormals();geometry.computeBoundingSphere();geometry.computeBoundingBox();
          }
        }
      }
      botHead=detail;head.add(detail.asset);syncHead();request();
    }).catch(fail);
  }
  function syncHead(){
    if(!botHead)return;
    const show=wantsHead();
    fallback.visible=neck.visible=!show;
    botHead.asset.visible=show;
    hat.rotation.x=show&&botHead.hatFit?botHead.hatFit.tilt:0;
    if(show&&botHead.hatFit){hat.scale.copy(botHead.hatFit.scale);hat.position.copy(botHead.hatFit.offset);}
    else{hat.scale.setScalar(1);hat.position.setScalar(0);}
    if(show)botHead.update(previousExpression,currentDetail==='full');
  }
  const jaw=figure?.jaw??.91;
  // The underside narrows towards the chin. Posterior rows roll into
  // the neck instead of ending in a horizontal disk below the skull.
  const headRows = [
    ...(figure ? [[-.096,.106,.08,-.019],[-.061,.082,.071,-.019],
      [-.046,.072,.067,-.019],[-.024,.068,.067,-.019],
      [-.016,.063,.068,-.015],[-.010,.061,.071,-.011],
      [-.006,.061,.079,-.004]] : []),
    ...(figure ? [
      [-.003,.045+.021*(figure.chin??.7),.088,.006],
      [.006,.043+.024*(figure.chin??.7),.095,.013],
      [.019,.042+.031*jaw,.087,.026],[.034,.046+.035*jaw,.093,.019],
    ] : [
      [-.003,.065,.094,.015],[.006,.061,.096,.016],
      [.019,.06+.009*jaw,.075,.039],[.034,.063+.014*jaw,.088,.024],
    ]),
    [.044,.078,.094,.018],[.053,.081,.099,.013],
    [.064,.084,.103,.01],[.074,.086,.106,.007],
    [.083,.087,.108,.005],[.095,.089,.111,.002],
    [.106,.09,.111,.001],[.116,.091,.11,.001],
    [.126,.092,.109,.002],[.137,.092,.108,.002],
    [.15,.091,.106,.001],[.167,.088,.102],
    [.184,.082,.095],[.2,.072,.083],
    [.213,.057,.067],[.223,.039,.045],[.229,.02,.025],[.23,.004,.006],
  ];
  const headPart=figure||fit?'head':null,skull=form(head,skin,headRows,headPart);
  const lowSkull=graphics?form(head,skin,headRows,headPart,false,{segments:headPart?24:12,refine:false,material:skull.material}):null;
  if(lowSkull)lowSkull.visible=false;
  let fullCurls=null,lowCurls=null,currentDetail='full';
  // Skin the throat between the collar and the head. Only the neck
  // vertices need updating, even when body mass changes head scale.
  const necks=new Map(),inverse=new T.Matrix4(),point=V();
  if(figure)for(const mesh of [skull,lowSkull].filter(Boolean)){
    const {position,normal}=mesh.geometry.attributes,neck=[];
    necks.set(mesh,{neck,last:new T.Matrix4()});
    for(let i=0;i<position.count;i++){
      const rest=V().fromBufferAttribute(position,i);
      if(rest.y>=.006)continue;
      neck.push({i,rest,n:V().fromBufferAttribute(normal,i),weight:1-T.MathUtils.smoothstep(rest.y,-.046,.006)});
    }
  }
  function flexNeck(){
    const mesh=currentDetail==='low'?lowSkull:skull,skin=necks.get(mesh);
    if(!skin)return;
    const {neck,last}=skin;
    head.updateMatrix();if(last.equals(head.matrix))return;
    last.copy(head.matrix);inverse.copy(head.matrix).invert();
    const {position,normal}=mesh.geometry.attributes;
    for(const {i,rest,n,weight} of neck){
      point.copy(rest).add(head.position).applyMatrix4(inverse).lerp(rest,1-weight);
      position.setXYZ(i,point.x,point.y,point.z);
      point.copy(n).transformDirection(inverse).lerp(n,1-weight).normalize();
      normal.setXYZ(i,point.x,point.y,point.z);
    }
    position.needsUpdate=normal.needsUpdate=true;
  }
  const facialFeatures={eyes:[],brows:[],mouth:null};
  const faceVertices=[];
  if(figure){
    const pos=skull.geometry.attributes.position;
    for(let i=0;i<pos.count;i++){
      const x=pos.getX(i),y=pos.getY(i),z=pos.getZ(i);
      if(z>.065&&y>.012&&y<.165)faceVertices.push({i,x,y,z});
    }
  }
  let previousExpression='';
  function expressFace(kind){
    if(previousExpression===kind)return;
    previousExpression=kind;
    const smile=kind==='smile'||kind==='grin'||kind==='wink',surprise=kind==='surprise',serious=kind==='serious'||kind==='angry',sad=kind==='sad',wink=kind==='wink';
    if(facialFeatures.mouth){
      const mouth=facialFeatures.mouth;
      mouth.scale.set(smile?.035:surprise?.013:.027,surprise?.013:smile?.008:.0035,.004);
      mouth.position.y=shape.mouth+(smile?.003:surprise||sad?-.006:0);
      smileCorners.forEach(o=>o.visible=smile);
      teeth.visible=kind==='grin';
      facialFeatures.eyes.forEach((o,i)=>o.scale.y=wink&&i===0?.0007:surprise?.009:smile?.0035:sad?.0025:.005);
      facialFeatures.brows.forEach(({o,s})=>{o.position.y=shape.brow+(surprise?.012:serious?-.007:0);o.rotation.z=serious?-s*.31:sad?s*.38:s*.13;});
    }
    if(faceVertices.length){
      const pos=skull.geometry.attributes.position,eye=shape.eye;
      for(const {i,x,y,z} of faceVertices){
        const mouth=Math.exp(-(((y-shape.mouth)/.025)**2))*Math.exp(-((x/.065)**2));
        const outer=Math.min(1,Math.abs(x)/.04);
        const brow=Math.exp(-(((y-eye-.022)/.019)**2))*Math.exp(-(((Math.abs(x)-.038)/.037)**2));
        const dy=mouth*(smile?.012*outer:surprise?-.009*(1-outer):sad?-.010*outer:0)+brow*(surprise?.009:serious?-.007*(1-outer):0);
        pos.setXYZ(i,x*(1+(smile?.07:surprise?-.09:0)*mouth),y+dy,z);
      }
      pos.needsUpdate=true;
    }
  }
  const smileCorners=[],teeth=oval(head,'#eee4da',0,shape.mouth+.002,.120,.021,.003,.002);
  teeth.visible=false;
  const capped=style.headwear==='cap'||style.headwear==='santa';
  if(!figure){
    if(style.hairstyle!=='male_bald'){
      if(!capped)oval(head, hair, 0, 0.175, -0.012, 0.101, style.hairstyle==='male_buzz'?.038:0.072, 0.118);
      oval(head, hair, 0, 0.124, -0.054, 0.097, 0.083, 0.072);
    }
    if(!fit)oval(head, skin, 0, 0.087, 0.114, 0.017, 0.024, 0.019);
    facialFeatures.mouth=oval(head, 0x522d27, 0, 0.043, 0.115, 0.029, 0.004, 0.004);
    for(const s of [-1,1]){
      const corner=oval(head,0x522d27,s*.025,.049,.112,.011,.003,.003);
      corner.rotation.z=s*.48;corner.visible=false;smileCorners.push(corner);
    }
    for (let s of [-1, 1]) {
        facialFeatures.eyes.push(oval(head,hair,s*shape.spacing,shape.eye,.105,.014,.005,.006));
        const brow=oval(head,hair,s*shape.spacing,shape.brow,.105,.023,.005,.006);
        brow.rotation.z=s*.13;facialFeatures.brows.push({o:brow,s});
    }
    if(!capped&&(!style.hairstyle||style.hairstyle.endsWith('_curls'))){
      const curls = add(
        head,
        new T.InstancedMesh(
          new T.SphereGeometry(1, 10, 7),
          materials.get(hair),
          42,
        ),
      );
      fullCurls=curls;
      for (let i = 0; i < 42; i++) {
          const a = i * 2.4,
            r = Math.sqrt(i / 42);
          curls.setMatrixAt(
            i,
            new T.Matrix4()
              .makeScale(0.023, 0.02 + 0.005 * Math.cos(i), 0.024)
              .setPosition(
                0.086 * r * Math.sin(a),
                0.183 + 0.05 * Math.sqrt(1 - r * r),
                0.098 * r * Math.cos(a) - 0.009,
              ),
          );
      }
      if(graphics){
        lowCurls=add(head,new T.InstancedMesh(new T.SphereGeometry(1,6,4),curls.material,42));
        lowCurls.instanceMatrix.copy(curls.instanceMatrix);lowCurls.instanceMatrix.needsUpdate=true;
        lowCurls.computeBoundingSphere();lowCurls.visible=false;
      }
    }
    if(style.gender!=='female'){
      if(style.facial_hair==='goatee')oval(head,hair,0,.013,.087,.025,.026,.031);
      if(style.facial_hair==='short_beard')oval(head,hair,0,.017,.066,.059,.024,.044);
      if(style.facial_hair==='full_beard')oval(head,hair,0,.006,.066,.066,.043,.046);
      if(['mustache','goatee','full_beard'].includes(style.facial_hair))for(const s of [-1,1])oval(head,hair,s*.018,.060,.118,.020,.006,.007);
    }
  }
  // Outer helix, concha and a small tragus meet the temple without a seam.
  const earY=shape.ear?.y??.092,earZ=shape.ear?.z??-.002;
  const concha=new T.Color(skin).multiplyScalar(.68);
  for(const s of [-1,1]){
    const x=s*(fit?shape.width(earY,.089):.088);
    const ear=oval(head,skin,x,earY,earZ,.011,.027,.016);
    ear.rotation.x=-.19;ear.rotation.z=-s*.18;
    oval(head,concha,x+s*.009,earY+.001,earZ,.003,.016,.009).rotation.x=-.19;
    oval(head,skin,x+s*.010,earY-.004,earZ+.009,.003,.006,.003);
    const ridge=new T.CatmullRomCurve3([
      [.007,.010,.009],[.008,.018,.006],[.008,.021,-.004],
      [.009,.014,-.011],[.009,-.001,-.012],[.009,-.014,-.006],[.007,-.021,.001]
    ].map(([dx,dy,dz])=>V(x+s*dx,earY+dy,earZ+dz-.16*dy)));
    head.add(new T.Mesh(new T.TubeGeometry(ridge,16,.0021,5,false),ear.material));
    oval(head,skin,x+s*.010,earY+.003,earZ-.003,.002,.009,.003).rotation.x=.20;
  }
  if(style.hairstyle?.startsWith('female_')){
    const pony=style.hairstyle==='female_ponytail';
    oval(head,hair,0,.116,-.059,.098,.105,.068);
    oval(head,hair,0,capped?.037:.065,-.132,pony ? .042 : .089,pony ? .122 : .101,.043).rotation.x=.4;
  }
  if(fallback){
    fallback.add(...head.children.slice());head.add(fallback);
    faceMode?.listeners.add(refreshHead);
    refreshHead();
  }
  const hat=new T.Group();
  head.add(hat);
  if(style.headwear==='cap'){
    const navy='#192e50',accent='#ff8536';
    form(hat,navy,[[.146,.105,.133,-.006],[.16,.107,.134,-.006],
      [.20,.102,.127,-.007],[.232,.085,.103,-.012],[.253,.055,.064,-.012],[.26,.012,.014,-.012]]);
    // The bill curves down at the sides and projects behind the head (-Z).
    const bill=new T.SphereGeometry(1,20,6),points=bill.attributes.position;
    for(let i=0;i<points.count;i++){
      const x=points.getX(i),z=points.getZ(i);
      points.setXYZ(i,.105*x,.166+.006*points.getY(i)-.024*x*x-.009*z,-.134+.088*z);
    }
    bill.computeVertexNormals();bill.deleteAttribute('uv');
    mesh(hat,bill,navy).name='cap-visor';
    oval(hat,accent,0,.263,-.012,.013,.007,.013);
    form(hat,accent,[[.15,.106,.134,-.006],[.157,.108,.135,-.006]]);
  }else if(style.headwear==='santa'){
    // Rings follow the fold towards the left temple (+X, +Z).
    // Height, width radius, depth radius, Z, tilt, X, yaw, crease depth.
    const rings=[
      [.170,.110,.132,-.007,0,0,0,0],[.207,.105,.124,-.006,0,0,0,0],
      [.233,.093,.106,.001,-.08,.003,.08,.002],
      [.246,.079,.081,.017,-.29,.013,.24,.004],
      [.251,.065,.054,.044,-.76,.033,.46,.008],
      [.250,.052,.034,.072,-1.34,.054,.60,.009],
      [.242,.042,.026,.094,-1.93,.071,.65,.006],
      [.224,.033,.020,.109,-2.53,.083,.65,.004],
      [.202,.023,.014,.116,-2.94,.089,.65,.002],
      [.179,.012,.010,.119,-3.10,.091,.65,0],
    ];
    const segments=16;
    const cloth=form(hat,'#c91932',rings,null,false,{segments}),g=cloth.geometry,pos=g.attributes.position;
    for(let i=0;i<pos.count;i++){
      const row=Math.floor(i/segments);
      const [y,w,,z,tilt,offset,yaw,crease]=rings[row===rings.length?0:Math.min(row,rings.length-1)];
      const x=pos.getX(i),depth=pos.getZ(i)-z;
      // Press a shallow off-centre pleat into the outer face of the fabric.
      const fold=depth<0?crease*Math.exp(-(((x/w+.23)/.33)**2)):0;
      const along=(depth+fold)*Math.cos(tilt);
      pos.setXYZ(i,offset+x*Math.cos(yaw)+along*Math.sin(yaw),
        y+(depth+fold)*Math.sin(tilt),z+along*Math.cos(yaw)-x*Math.sin(yaw));
    }
    g.computeVertexNormals();
    const snow='#fff6e8';
    form(hat,snow,[[.136,.103,.130,-.007],[.144,.115,.141,-.007],
      [.165,.119,.144,-.007],[.184,.114,.139,-.007],[.191,.105,.128,-.007]]);
    oval(hat,snow,.091,.164,.119,.033,.034,.033).name='santa-pom';
  }else if(accessories.includes('headband')&&!figure)
    form(hat,trim,[[.135,.098,.116,.003],[.165,.098,.114,.002]]);
  const numberPatches=[];
  // Imported outfit artwork may already contain lettering and numbers.
  // Never paint a second number on top of it. Explicitly numberless kit
  // designs and the procedural jersey still accept a gameplay number.
  if(!wear.tee&&wear.number!=='hide'&&(!jerseyArt||kit?.numberEnabled===false||!kit&&style.gameNumber))for (let s of [-1, 1]) {
    // The front of a selected raster avatar already has its original number.
    // The rear is procedural, so repeat exactly that number there only.
    if(!kit&&figure&&style.fixedNumber!=null&&s===1)continue;
    const canvas = document.createElement("canvas");
    canvas.width = canvas.height = 256;
    const ctx = canvas.getContext("2d");
    const tex = new T.CanvasTexture(canvas);
    tex.colorSpace = T.SRGBColorSpace;
    const draw=value=>{
      ctx.clearRect?.(0,0,256,256);
      if(dressed&&!style.gameNumber){ctx.fillStyle=cloth;ctx.fillRect?.(12,48,232,185);}
      ctx.fillStyle=new T.Color(cloth).getHSL({h:0,s:0,l:0}).l>.60?'#172842':'#fff9eb';
      ctx.textAlign="center";
      if(!dressed){ctx.font="bold 42px Arial";ctx.fillText("MSKBA",128,46);}
      ctx.font="bold 175px Arial";ctx.fillText(String(value).padStart(2,'0'),128,211);
      tex.needsUpdate=true;
    };
    numberPatches.push(draw);draw(number);
    const patch = new T.PlaneGeometry(0.178, 0.192, 16, 16);
    const shape=style.gender==='female'?femaleTorsoRows(torsoRows):torsoRows;
    const vertices = patch.attributes.position;
    for (let i = 0; i < vertices.count; i++) {
      const x = vertices.getX(i),
        y = vertices.getY(i) + 0.355;

      const high=shape.findIndex(r=>r[0]>=y);
      const lo=shape[high-1],hi=shape[high];
      const at=k=>T.MathUtils.lerp(lo[k]??0,hi[k]??0,(y-lo[0])/(hi[0]-lo[0]));
      vertices.setXYZ(i,s*x,y,at(3)+s*(at(2)*Math.sqrt(1-(x/at(1))**2)+.003)+(s===1&&style.gender==='female'?femaleChestOffset(y,x,Math.sqrt(1-(x/at(1))**2),style.chest_volume):0));
    }
    patch.name='court-number';
    patch.computeVertexNormals();
    add(
      body,
      new T.Mesh(
        patch,
        new T.MeshStandardMaterial({
          map: tex,
          transparent: true,
          depthWrite: false,
        }),
      ),
    );
  }
  // Rings on either side of the joint are part of one continuous surface.
  // Transport the cross-section along the bend instead of twisting the skin
  // with the independent roll of the two IK segments.
  const bends=[];
  let firstPersonView=false;
  function joint(upper,lower,rows,foreOnly=false){
    const tube=form(root,skin,rows.map(([y,w,d])=>[y,w,d]));
    tube.frustumCulled=false;
    const g=tube.geometry,points=g.attributes.position,rest=points.clone();
    const a=V(),b=V(),v=V(),q=new T.Quaternion(),turn=new T.Quaternion();
    const identity=new T.Quaternion();
    bends.push(()=>{
      a.copy(up).applyQuaternion(upper.quaternion);
      b.copy(up).applyQuaternion(lower.quaternion);
      turn.setFromUnitVectors(b,a);
      for(let j=0;j<rows.length;j++){
        const [y,,,blend]=rows[j];
        q.slerpQuaternions(identity,turn,blend).multiply(lower.quaternion);
        // Round the inside of a flexed elbow or knee using a quadratic
        // centreline over four centimetres on each side of the joint.
        const radius=.044;
        const t=T.MathUtils.clamp((y+radius)/(2*radius),0,1);
        for(let i=j*16;i<(j+1)*16;i++){
          v.set(rest.getX(i),0,rest.getZ(i)).applyQuaternion(q).add(lower.position);

          if(Math.abs(y)<radius)v.addScaledVector(a,radius*t*t).addScaledVector(b,-radius*(1-t)**2);
          else v.addScaledVector(y>0?a:b,y+(lower.userData.callFit??0)*(y>0?-.042:.04)*((y>0?y:-y)-radius)/((y>0?.33:.28)-radius)*(y>0?1:-1));
          points.setXYZ(i,v.x,v.y,v.z);
        }
      }
      for(let i=0;i<32;i++){
        const j=i<16?i:rows.length*16-32+i;
        points.copyAt(rows.length*16+i,points,j);
      }
      points.needsUpdate=true;
      g.computeVertexNormals();
    });
    return tube;
  }
  const limbs = [-1, 1].map((s) => {
    const segment = () => add(root, new T.Group());
    const thigh = segment(),
      shin = segment(),
      shoe = segment(),
      arm = segment(),
      fore = segment(),
      hand = segment();
    // Segments run from proximal joint down local Y.
    joint(thigh,shin,[
      [-.46,.036,.042,0],[-.35,.04,.045,0],[-.21,.061,.071,0],
      [-.145,.066,.074,0],[-.067,.054,.06,0],[-.028,.059,.068,.2],
      [0,.063,.071,.5],[.035,.068,.072,.8],[.09,.078,.084,1],[.28,.098,.11,1],
    ]);
    form(thigh, cloth, [
      [-0.362-wear.extra, 0.108, 0.117],
      [-0.31-wear.extra, 0.109, 0.123],
      [-0.12, 0.113, 0.126],
      [0.014, 0.095, 0.115],
      [0.039, 0.068, 0.094],
    ],dressed?'shorts'+s:null).name='court-shorts';
    form(thigh, trim, [
      [-0.364-wear.extra, 0.111, 0.121],
      [-0.349-wear.extra, 0.112, 0.123],
    ]);
    if(!dressed)form(thigh, white, [
      [-0.333-wear.extra, 0.111, 0.122],
      [-0.326-wear.extra, 0.111, 0.123],
    ]);
    form(shin, white, [
      [-0.47, 0.046, 0.054],
      [-0.264, 0.061, 0.071],
    ]);
    form(shin, cloth, [
      [-0.302, 0.061, 0.072],
      [-0.288, 0.063, 0.074],
    ]);
    form(shoe, shoes, [
      [-0.087, 0.064, 0.149, 0.062],
      [-0.052, 0.065, 0.148, 0.062],
      [-0.031, 0.059, 0.134, 0.05],
      [0.012, 0.054, 0.084, 0.003],
      [0.034, 0.049, 0.063, -0.018],
    ],figure?'shoe'+s:null);
    form(shoe, trim, [
      [-0.094, 0.063, 0.149, 0.061],
      [-0.074, 0.067, 0.154, 0.061],
      [-0.067, 0.068, 0.154, 0.061],
    ]);
    if(!figure)oval(shoe, cloth, 0, -0.013, 0.079, 0.04, 0.018, 0.062).rotation.x = 0.44;
    const armSkin=joint(arm,fore,[
      [-.28,.027,.031,0],[-.253,.028,.032,0],[-.206,.032,.037,0],
      [-.155,.041,.046,0],[-.105,.048,.054,0],[-.079,.05,.055,0],
      [-.048,.047,.049,.05],[-.023,.041,.044,.21],[0,.042,.044,.5],
      [.025,.04,.043,.82],[.052,.043,.05,1],[.087,.05,.061,1],
      [.134,.056,.069,1],[.167,.057,.071,1],[.207,.055,.064,1],
      [.229,.056,.061,1],[.257,.064,.071,1],[.295,.069,.077,1],
      [.327,.068,.075,1],[.35,.061,.067,1],[.369,.044,.052,1],
      [.381,.026,.033,1],[.384,.009,.012,1],
    ],true);
    if(wear.shirt!=='jersey'){
      const cuff=wear.loose?-.225:-.168, gap=wear.loose?.018:0;
      form(arm,wear.fabric,[
        [cuff,.071+gap,.083+gap],[cuff+.012,.072+gap,.084+gap],
        [-.06,.08+gap,.092+gap],[.002,.08+gap,.089+gap],
        [.036,.057+gap,.067+gap],[.06,.012,.018],
      ]).name='court-sleeve';
    }
    const side=s<0?'right':'left';
    if(accessories.includes('elbow_'+side))oval(fore,cloth,0,0,0,.053,.074,.057);
    if(accessories.includes('knee_'+side))oval(shin,cloth,0,0,0,.078,.099,.085);
    // Round wrist socket follows the hand during flexion at release.
    oval(hand,skin,0,0,0,.029,.026,.031);
    if (accessories.includes('wristband_'+side)||(!style.attributes&&s<0))
      form(fore, white, [
        [-0.254, 0.036, 0.039],
        [-0.213, 0.038, 0.043],
      ]);
    oval(hand,skin,0,0,.046,.043,.021,.063);
    const fingers=[];
    for(let i=0;i<4;i++){
      const length=[.076,.084,.078,.062][i];
      const finger=add(hand,new T.Group(),s*(i-1.5)*.02,-.004,.082);
      finger.rotation.set(.16+i*.055,s*(i-1.5)*.045,0);
      oval(finger,skin,0,0,length*.24,.011,.0115,length*.36);
      const tip=add(finger,new T.Group(),0,0,length*.48);
      oval(tip,skin,0,0,length*.23,.01,.01,length*.33);
      fingers.push({finger,tip});
    }
    hand.name=s===1?'player-hand-left':'player-hand-right';
    const thumb=oval(hand,skin,-s*.039,-.012,.055,.014,.015,.04);
    thumb.name=s===1?'player-thumb-left':'player-thumb-right';thumb.rotation.y=-s*.51;
    for(const [joint,node] of Object.entries({thigh,shin,shoe,arm,fore,hand})){
      if(!node.name)node.name=(s<0?'right-':'left-')+joint;
    }
    return { s, thigh, shin, shoe, arm, fore, hand, fingers, thumb, armSkin };
  });
  let mergedCalls=0;
  if(graphics){
    const removed=new Set(),exclude=new Set([fallback?neck:null,skull,lowSkull,teeth,...smileCorners,facialFeatures.mouth,...facialFeatures.eyes,...facialFeatures.brows.map(b=>b.o),...limbs.map(l=>l.thumb)]);
    for(const bone of [body,head,...(fallback?[fallback]:[]),...limbs.flatMap(l=>[l.thigh,l.shin,l.shoe,l.arm,l.fore,l.hand])])mergedCalls+=mergeRigidParts(bone,exclude,removed);
    const used=new Set();root.traverse(o=>{if(o.isMesh)used.add(o.geometry);});
    for(const geometry of removed)if(!used.has(geometry))geometry.dispose();
  }
  // Keep the animated bones and exact hand/phone transforms; only the
  // sphere tessellation of the remaining oval meshes changes.
  const smallOvals=[];
  if(graphics)root.traverse(o=>{if(o.isMesh&&o.geometry===sphere)smallOvals.push(o);});
  const lowSphere=smallOvals.length?new T.SphereGeometry(1,8,5):null;
  function setDetail(value){
    const next=graphics&&value==='low'?'low':'full';
    if(next===currentDetail)return;
    currentDetail=next;
    if(lowSkull){skull.visible=next==='full';lowSkull.visible=next==='low';}
    if(lowCurls){fullCurls.visible=next==='full';lowCurls.visible=next==='low';}
    syncHead();
    if(lowSphere)for(const mesh of smallOvals)mesh.geometry=next==='low'?lowSphere:sphere;
  }
  // Two-link inverse kinematics with a pole vector to choose the bend plane.
  function solve(first, second, start, end, pole, a, b) {
    const axis = end.clone().sub(start),
      d = T.MathUtils.clamp(
        axis.length(),
        Math.abs(a - b) + 0.001,
        a + b - 0.0001,
      );
    axis.normalize();
    const along = (a * a - b * b + d * d) / (2 * d);
    const mid = start
      .clone()
      .addScaledVector(axis, along)
      .addScaledVector(
        pole.addScaledVector(axis, -pole.dot(axis)).normalize(),
        Math.sqrt(Math.max(0, a * a - along * along)),
      );
    const tip = start.clone().addScaledVector(axis, d);
    for (const [bone, p, q] of [
      [first, start, mid],
      [second, mid, tip],
    ]) {
      bone.position.copy(p);
      bone.quaternion.setFromUnitVectors(
        up.clone().negate(),
        q.clone().sub(p).normalize(),
      );
    }
    return tip;
  }
  // Props are entirely local scene objects; no camera capture or recording.
  const phone=mesh(root,new T.BoxGeometry(.074,.143,.012),'#20252a');phone.name='spectator-phone';
  const phoneScreen=mesh(phone,new T.PlaneGeometry(.062,.126),'#7a9db7',0,0,-.0065);
  phoneScreen.rotation.y=Math.PI;
  const feedRows=Array.from({length:4},(_,i)=>mesh(phone,new T.PlaneGeometry(.047,.018),['#dce8f3','#b7d1dc','#e8c89f','#b5c5a6'][i],0,0,-.007));
  for(const row of feedRows){row.rotation.y=Math.PI;row.visible=false;}
  const flashMark=mesh(phone,new T.SphereGeometry(.016,8,6),'#fff9e8',.023,.053,.015);
  flashMark.material=new T.MeshBasicMaterial({color:0xffffff,toneMapped:false});
  phone.visible=false;flashMark.visible=false;
  function pose({
    time,spectator=null,attentionYaw=0,attentionBody=0,passSignal=0,pickupGrip=0,throwPhase=0,throwHand=-1,
    stride = 0,
    walking = 0, lateral=0, longitudinal=1, push=0,
    reach = 0, fakePush=0, showSide=1, behindPush=0, catchPose=0, twoHand=0, runningJump=0, jumpLoad=0, airborne=0,
    bend = 0,
    ball,
    beat = 0,
    gather = 0,
    extend = 0,
    dip = 0,
    follow = 0,
    jumper=false,guidePeak=0,elevation=0,hanging=0,steps=0,twoStep=null,approach=0,groundTravel=0,scoop=false,palmTurn=0,layupAir=0,layupHand=-1,exhaustion=0,warmupTime=0,run = 0, shield = 0, side = -1, transfer = 0, leg = 0, drive = 0, spin = 0, spinSide = 0, dunk = false, dunkHand=0, dunkGather=0, dunkLeg=-1, dunkHop=0, dunkMotion=0, dunkFollow=0, contest = 0, blocking = 0,
  }) {
    bend=Math.max(bend,spectator?.pickupBend??0);
    // The finish owns the gait: no extra running cycle over the two contacts.
    if(twoStep){walking=0;run=0;}
    const cycle = tau * stride,
      breath = Math.sin(time * 3);
    const standing=spectator?.standing??0,wallLean=spectator?.wallLean??0;
    const sit=spectator?.sit??0,rest=spectator?.rest??0,filming=spectator?.phone??0,talk=spectator?.talk??0;
    const running=run*walking*Math.max(0,longitudinal)*(1-sit)*(1-Math.max(contest,transfer,bend,dunkMotion,spin));
    const toeHop=warmupHop(warmupTime);
    exhaustion=Math.max(exhaustion,fatigueWeight(warmupTime));
    const warmBend=warmupTime>9&&warmupTime<12.1?.48*Math.sin((warmupTime-9)*Math.PI/1.5)**2:0;
    let lean=warmBend+(.82+.035*Math.sin(time*5.5))*exhaustion+(.012+.084*reach+.15*contest+.06*dip+.91*bend+.016*beat+.16*transfer)*(1-running)*(1-sit)+running*(.175+.045*reach)+sit*(.13+.83*rest)-wallLean*.075;
    // At right foot contact the right hip leads and the right shoulder trails.
    const twist=running*Math.cos(cycle+.42);
    const pelvicYaw=-.105*twist;
    const shoulderYaw=.182*twist*(1-.38*reach);
    // At rest the ankles sit 9.5 cm above the floor. Leave a small knee
    // bend, then lower the pelvis only under load or during weight transfer.
    let hip=T.MathUtils.lerp(1.011-.115*dip-.044*reach-(.423+.106*pickupGrip)*bend-.043*walking
      -.026*walking*(1-run)*Math.cos(2*cycle)-.016*beat+.0015*breath-.042*run*walking
      -.14*exhaustion-.114*transfer-.095*contest-.100*spin-.024*running*Math.cos(2*(cycle-.91)),(spectator?.hip??.64),sit);
    if(twoStep?.phase==='ground'){
      const t=twoStep.t;
      hip=.97-.065*Math.exp(-(((t-FIRST_CONTACT-.055)/.085)**2))
        -.10*Math.exp(-(((t-SECOND_CONTACT-.035)/.075)**2))+.047*T.MathUtils.smoothstep(t,SECOND_CONTACT,1);
    }
    // Leave enough leg length for the planted shoe even on a long stride.
    if(twoStep){
      const foot=twoStepFoot(twoStep,twoStep.plant,groundTravel);
      const load=twoStep.phase==='ground'?T.MathUtils.smoothstep(twoStep.t,.70,SECOND_CONTACT):1-twoStep.airRise;
      const limit=foot.y+Math.sqrt(Math.max(0,.918**2-foot.z**2));
      hip-=load*Math.max(0,hip-limit);
    }
    const falling=!!spectator?.fallFront;
    const fallPhase=T.MathUtils.clamp(spectator?.fallPhase??0,0,2);
    const forwardFall=spectator?.fallFront===1,fallSide=spectator?.fallSide??0;
    const fallKey=(keys)=>{
      for(let i=1;i<keys.length;i++)if(fallPhase<=keys[i][0]){
        const a=keys[i-1],b=keys[i];return T.MathUtils.lerp(a[1],b[1],T.MathUtils.smoothstep(fallPhase,a[0],b[0]));
      }return keys.at(-1)[1];
    };
    const collapse=falling?fallKey([[0,0],[.22,.25],[.64,1],[1,1],[1.40,.75],[1.72,.35],[2,0]]):0;
    let fallShift=0;
    if(falling){
      hip=fallKey(forwardFall?[[0,hip],[.24,.84],[.58,.44],[.87,.25],[1,.24],[1.25,.36],[1.48,.46],[1.72,.70],[2,1.011]]:
        [[0,hip],[.22,.82],[.52,.40],[.86,.24],[1,.24],[1.28,.34],[1.55,.47],[1.78,.76],[2,1.011]]);
      lean=fallKey(forwardFall?[[0,lean],[.22,.34],[.60,.92],[.9,1.27],[1,1.30],[1.30,.98],[1.52,.65],[1.75,.41],[2,.012]]:
        [[0,lean],[.20,-.26],[.53,-.42],[.88,-.43],[1,-.38],[1.28,.48],[1.55,.73],[1.80,.36],[2,.012]]);
      if(spectator?.fallLegs)hip-=.16*Math.sin(Math.PI*T.MathUtils.clamp(fallPhase/.65,0,1));
      fallShift=fallKey(forwardFall?[[0,0],[.5,.16],[1,.34],[1.5,.04],[2,0]]:[[0,0],[.5,-.10],[1,-.22],[1.6,0],[2,0]]);
    }
    body.position.set(
      -.021*walking*Math.sin(cycle)+side*.028*reach+.032*lateral*walking+fallSide*collapse*.13,
      hip,
      -.052*reach*(1-running)-.168*bend+.025*running-wallLean*.075+fallShift,
    );
    body.rotation.set(
      lean+(jumper?.095*dip-.052*elevation:0),
      (jumper?.135*gather:0)+shoulderYaw+.105*walking*(1-running)*Math.cos(cycle)*longitudinal-side*.095*reach*(1-running)+.17*lateral*walking,
      -.023*walking*Math.sin(cycle)-.036*twist-.055*lateral*walking+(warmupTime>10.5&&warmupTime<12.1?.22*Math.sin((warmupTime-10.5)*Math.PI*2):0),
      "YXZ",
    );
    if(falling){const flinch=Math.min(1,spectator?.groundFlinch??0);body.rotation.z=-fallSide*collapse*.22+.15*flinch;body.rotation.y=fallSide*collapse*.12;body.rotation.x+=.12*flinch;}
    body.rotation.y+=attentionBody+side*.32*behindPush;
    head.rotation.y=-body.rotation.y*.8+attentionYaw;
    head.rotation.z=-body.rotation.z*.65;
    head.rotation.x = falling?-lean*.28: -lean * 0.75 + 0.04 * reach + 0.28 * bend - 0.33 * gather;
    const roll=headRoll(warmupTime);
    if(roll){head.rotation.y+=roll.yaw;head.rotation.x+=roll.pitch;}
    if(sit||standing){
      head.rotation.y+=(spectator?.headYaw??0)*Math.max(sit,standing);
      head.rotation.x+=rest*.65+(spectator?.headDown??0)+Math.sin(time*5.2)*talk*.045;
    }
    head.rotation.y=T.MathUtils.clamp(head.rotation.y,-Math.PI/3,Math.PI/3);
    flexNeck();
    expressFace(spectator?.expression??'neutral');
    syncHead();
    const selfie=!!spectator?.selfie;
    const photoGesture=spectator?.photoGesture,photoWeight=spectator?.photoGestureWeight??0;
    phone.visible=filming>.12;
    flashMark.visible=filming>.7&&(spectator?.flash??0)>0;
    const scroll=spectator?.scroll??0,show=spectator?.showPhone??0;
    const phoneShowSide=spectator?.showSide??1;
    const phoneYaw=T.MathUtils.lerp(T.MathUtils.clamp(spectator?.phoneYaw??0,-1.45,1.45),phoneShowSide*-.85,show)*(1-scroll);
    const phonePitch=T.MathUtils.lerp(T.MathUtils.clamp(spectator?.phonePitch??0,-.75,.65),-.72,Math.max(scroll,show*.65));
    const phoneCall=T.MathUtils.clamp(spectator?.phoneCall??0,0,1),phoneAside=T.MathUtils.clamp(spectator?.phoneAside??0,0,1);
    const phoneCenter=selfie?V(-.24,hip+.61,.73):V(Math.sin(phoneYaw)*.17+show*phoneShowSide*.10,hip+.48-.20*Math.max(scroll,show*.55),.36);
    const phoneAim=V(Math.sin(phoneYaw)*Math.cos(phonePitch),Math.sin(phonePitch),Math.cos(phoneYaw)*Math.cos(phonePitch));
    if(phoneCall>0.001){
      // Anchor to the actual articulated ear; when interrupted the same
      // handset moves a little out and down, remaining in the right hand.
      const ear=V(-.122-.10*phoneAside,.102-.06*phoneAside,.012+.075*phoneAside)
        .applyQuaternion(head.quaternion).add(head.position).applyQuaternion(body.quaternion).add(body.position);
      const outward=V(-1,0,.12+.30*phoneAside).applyQuaternion(head.quaternion).applyQuaternion(body.quaternion).normalize();
      phoneCenter.lerp(ear,phoneCall);phoneCenter.x-=.32*phoneCall*(1-phoneCall);phoneAim.lerp(outward,phoneCall).normalize();
    }
    else if(selfie)phoneAim.set(0,0,1);
    else if(spectator?.phoneLook&&filming>.12)phoneAim.copy(spectator.phoneLook).sub(phoneCenter).normalize();
    const phoneRight=V(0,1,0).cross(phoneAim).normalize();
    if(phoneRight.lengthSq()<.001)phoneRight.set(1,0,0);
    const phoneUp=phoneAim.clone().cross(phoneRight).normalize();
    // Динамик прилегает к уху, нижний край направлен к подбородку.
    if(phoneCall){
      phoneRight.applyAxisAngle(phoneAim,.38*phoneCall);
      phoneUp.crossVectors(phoneAim,phoneRight);
      phoneCenter.addScaledVector(phoneUp,-.056*phoneCall);
    }
    phone.position.copy(phoneCenter);
    let primaryGrip=null;

    phone.quaternion.setFromRotationMatrix(new T.Matrix4().makeBasis(phoneRight,phoneUp,phoneAim));
    const scrollPhase=(time*.65)%1;
    for(const [i,row] of feedRows.entries()){
      const y=((i*.028+scrollPhase*.112)%.112)-.056;
      row.position.y=y;row.visible=filming>.5&&(scroll>.3||show>.3)&&Math.abs(y)<.046;
    }

    for (const { s, thigh, shin, shoe, arm, fore, hand, fingers, thumb } of limbs) {
      const step = (stride + (s < 0 ? 1.5 : 1)) % 1;
      // Constant speed during support matches the distance-driven stride.
      // Swing returns the foot along a smooth heel-to-toe arc.
      const support=T.MathUtils.lerp(.54,supportPhase,run);
      const halfStep=strideLength(run)*support/2;
      const recovery=T.MathUtils.clamp((step-support)/(1-support),0,1);
      const offset=step<support?halfStep*(1-2*step/support):-halfStep*Math.cos(recovery*Math.PI);
      const lift=Math.sin(recovery*Math.PI);
      const highKnee=(s<0?1:0)*Math.max(drive,runningJump*.62);
      const split=leg?(s===leg?1:-1)*transfer:0;
      const travel=offset*walking;
      const shuffle=Math.abs(lateral)*walking;
      const foot = V(
        s*(.112+.037*reach-.023*walking+.095*transfer+.066*contest+.063*shuffle)+travel*lateral*.29,
        .095+walking*lift*T.MathUtils.lerp(.077,.262+.096*Math.cos(recovery*Math.PI),run)
          +.34*highKnee+.093*Math.max(0,split),
        travel*longitudinal+s*(.055*reach+.07*shuffle)
          +.255*split+.23*highKnee-.16*Math.max(drive,runningJump)*(s>0?1:0)
      );
      // The planted foot cancels root travel until toe-off.
      const smoothKey=(t,keys)=>{
        for(let i=1;i<keys.length;i++)if(t<=keys[i][0]){
          const a=keys[i-1],b=keys[i],u=T.MathUtils.smoothstep(t,a[0],b[0]);return T.MathUtils.lerp(a[1],b[1],u);
        }return keys.at(-1)[1];
      };
      const toeOff=.285-strideLength(1)*supportPhase;
      const rz=step<supportPhase?.285-strideLength(1)*step:
        smoothKey(step,[[supportPhase,toeOff],[.44,-.55],[.62,-.23],[.81,.27],[.92,.36],[1,.285]]);
      const footPitch=smoothKey(step,[[0,-.08],[.1,0],[.22,.04],[supportPhase,.82],[.49,1.15],[.73,.14],[.9,-.21],[1,-.08]]);
      const ry=step<supportPhase?.095*Math.cos(footPitch)+.21*Math.max(0,Math.sin(footPitch)):
        smoothKey(step,[[supportPhase,.218],[.5,.465],[.64,.405],[.82,.225],[1,.095]]);
      foot.lerp(V(s*.095,ry,rz),running);
      if(jumper){
        const toe=.17*elevation;
        foot.lerp(V(s*(.139-.036*elevation),.095+.035*elevation,
          (s<0?.075:-.061)+toe),gather);
      }
      foot.y+=.075*airborne;
      foot.z-=(.095+.035*s)*airborne;
      const stretch=warmupTime>0&&warmupTime<6&&(warmupTime<3?s===-1:s===1)?Math.sin(Math.PI*(warmupTime%3)/3)**2:0;
      if(stretch)foot.lerp(V(s*.13,.60,-.33),stretch);
      if(steps&&!twoStep){
        const right=s<0;
        const u=T.MathUtils.clamp(right?approach/.29:(approach-.41)/.36,0,1);
        const push=right?T.MathUtils.smoothstep(approach,.53,.98):0;
        const planted=T.MathUtils.clamp(((right?.42:.89)-approach)*groundTravel,-.37,.37);
        const stride=T.MathUtils.lerp(right?-.23:-.12,planted,T.MathUtils.smoothstep(u,0,1));
        foot.lerp(V(s*.105,.095+.19*Math.sin(Math.PI*u)+.23*push,T.MathUtils.lerp(stride,.16,push)),T.MathUtils.smoothstep(approach,0,.1));
      }
      if(hanging)foot.lerp(V(s*.13,.20,-.23),hanging);
      if(layupAir)foot.lerp(V(s*.105,.095+(s<0?.29:.08)*layupAir,s<0?.25:-.23),layupAir);
      if(dunkHop)foot.lerp(V(s*.13,.095+.21*dunkHop,-.16*dunkHop),dunkHop);
      if(dunk&&dunkMotion&&!dunkHop){const lead=s===dunkLeg;foot.lerp(V(s*.105,.095+(lead?.30:.12)*dunkMotion,lead?.23:-.20),dunkMotion*.85);}
      const finishFoot=twoStepFoot(twoStep,s,groundTravel);
      if(finishFoot&&!hanging)foot.set(finishFoot.x,finishFoot.y,finishFoot.z);
      if(spin){
        // Pivot on the inside foot; the free foot sweeps behind the body.
        const pivot=s===spinSide;
        foot.lerp(V(s*(pivot?.07:.23),.095+(pivot?0:.15*spin),pivot?.055:-.28*spin),spin);
      }
      if(sit)foot.lerp(V(s*.14,.095,.49),sit);
      if(falling){
        const z=fallKey(forwardFall?[[0,0],[.25,-.12],[.72,-.66],[1,-.78],[1.30,-.34],[1.55,s<0?.29:-.16],[1.85,.05],[2,0]]:
          [[0,0],[.25,.21],[.72,.62],[1,.75],[1.28,.53],[1.58,s<0?.13:.27],[2,0]]);
        const y=fallKey(forwardFall?[[0,.095],[.25,.095],[.72,.12],[1,.095],[1.35,s<0?.095:.15],[2,.095]]:
          [[0,.095],[.30,.095],[.65,.18],[1,.095],[1.5,.095],[2,.095]]);
        foot.set(s*(.112+.075*collapse)+fallSide*.10*collapse,y,z+s*fallSide*.10*collapse);
      }
      const kick=s===-1?(spectator?.kick??0):0;
      if(kick){
        const point=spectator?.kickPoint;
        const contact=point?V(point.x-.08,.10,Math.max(.18,point.z-.17)):V(-.15,.18,.51);
        foot.lerp(contact,kick);
      }
      const base = V(s * 0.092,0,0).applyAxisAngle(V(0,1,0),pelvicYaw).add(V(body.position.x,hip,body.position.z));
      shoe.position.copy(
        solve(thigh, shin, base, foot, V(s*(.055+.12*contest),0,1), 0.46, 0.46),
      );
      shoe.rotation.set(walking*lift*((.52+.46*run)*Math.cos(recovery*Math.PI)+.28*run)+.39*highKnee, s*(.075-.046*walking), 0);
      shoe.rotation.x=T.MathUtils.lerp(shoe.rotation.x,footPitch,running)+.38*airborne;shoe.rotation.y*=1-running;
      if(jumper)shoe.rotation.x+=.38*elevation;
      if(finishFoot&&!hanging)shoe.rotation.x=finishFoot.pitch;
      if(toeHop){shoe.position.y+=.018*toeHop.toe;shoe.rotation.x+=.24*toeHop.toe;}
      const knee=shin.position.clone();
      const shoulder = V(s*(.176+.012*gather),.475+.016*gather+.02*blocking,.014+.04*gather)
        .applyQuaternion(body.quaternion)
        .add(body.position);
      // Opposite arm leads the high knee. Open the elbow on the backswing
      // and bring the wrist slightly inward on the return.
      const swing=-Math.cos(tau*step+.36)*longitudinal;
      const forwardPump=(1+swing)/2;
      const armAngle=-.245+.79*swing;
      const elbowAngle=armAngle+1.04+.61*forwardPump;
      const spread=.24+.13*(1-forwardPump)+.15*reach+.18*shuffle;
      const upper=V(s*spread,-Math.cos(armAngle),Math.sin(armAngle)).setLength(.33);
      const lower=V(s*(.09-.38*forwardPump+.12*reach),-Math.cos(elbowAngle),Math.sin(elbowAngle)).setLength(.28);
      const runTarget=shoulder.clone().add(upper).add(lower);
      const target=shoulder.clone().add(V(
        s*(.075+.013*walking),-.598+.045*walking+.042*reach,
        .025-travel*longitudinal*.78));
      const armRun=run*walking*(1-sit)*(1-spin)*(1-contest);
      target.lerp(runTarget,armRun);
      const runningPole=upper;
      if(jumpLoad)target.lerp(shoulder.clone().add(V(s*.17,-.44,-.32)),jumpLoad);
      if(airborne)target.lerp(shoulder.clone().add(V(s*.22,.24-.12*s*runningJump,.385)),airborne);
      if(warmupTime>6&&warmupTime<9&&airborne)target.lerp(V(s*.20,2.13,.14),airborne);
      const control=s===side?reach*(1-twoHand):0;
      if(control){
        target.lerp(V(ball.x, Math.max(ball.y+.142,.99-.28*beat-.72*bend-.48*transfer-.12*run),ball.z-.066),control);
      }else{
        target.lerp(V(s*.438,hip+.314,.389),shield*reach);
        target.lerp(V(s*.36,hip+.24,.34+.21*contest),contest);
      }
      if(spin){
        // Widen the controlling arm's sweep while keeping the wrist just
        // above the bouncing ball. The opposite arm balances the turn.
        if(s===side)target.lerp(V(ball.x,ball.y+.115,ball.z-.035),spin);
        else target.lerp(shoulder.clone().add(V(s*.38,-.24,-.16)),spin*.8);
      }
      if (gather > 0) {
        const guide = s > 0;
        const grip = V(
          ball.x + s * (guide ? 0.139 : 0.055),
          ball.y - (guide ? 0.055 : 0.143),
          ball.z - 0.078,
        );
        const wrist = guide ? V(.22+.12*follow,1.81-.44*drive-.35*follow,.37-.09*follow) :
          V(-.065,2.071+(dunk?.035:0),.249+.035*drive);
        if(jumper){
          if(guide){
            grip.lerp(V(.068+.115*extend,1.775-.018*extend,.337+.04*extend),guidePeak);
          }else{
            grip.set(ball.x-.021,ball.y-.12,ball.z-.063);
            grip.lerp(V(-.099,1.985,.437),follow);
          }
        }else grip.lerp(wrist, extend);
        target.lerp(grip, gather);
      }
      const dunkArm=dunk&&dunkMotion>0&&(dunkHand===0||s===dunkHand);
      if(dunk&&dunkMotion){
        if(dunkArm){
          const wrist=V(ball.x+s*(dunkHand===0?.095:.035),ball.y-.185,ball.z-.09);
          wrist.y-=.03*dunkFollow;
          target.lerp(wrist,dunkMotion);
        }else{
          target.lerp(V(s*.31,hip+.28,.08),dunkMotion);
        }
      }
      const freeArm=layupAir>0&&s!==layupHand;
      const roll=(12+78*palmTurn)*Math.PI/180;
      const underhand=scoop&&s===layupHand&&layupAir>0;
      if(push)target.lerp(V(s*.135,1.29,.62),push);
      if(fakePush)target.lerp(V(ball.x+s*.105,ball.y-.075,ball.z-.055),fakePush);
      if(behindPush){
        const wrist=s===side?V(ball.x+s*.11,ball.y+.045,ball.z+.055):V(s*.46,hip+.27,.31);
        target.lerp(wrist,behindPush);
      }
      const receive=Math.max(catchPose,twoHand,dunkGather);
      if(receive){
        const low=T.MathUtils.clamp((.84-ball.y)/.68,0,1);
        target.lerp(V(ball.x+s*.139,ball.y-.054+.142*low,ball.z-.075),receive);
      }
      if(blocking)target.lerp(V(s*.22,2.13,.25),blocking);
      // One open hand above the shoulder; keep the other arm in its gait.
      // Receiving, jumping and defensive actions retain priority.
      const call=Math.max(0,s*passSignal)*(1-Math.max(receive,blocking,gather,sit));
      if(call)target.lerp(shoulder.clone().add(V(s*.19,.53,.12)),call);
      const throwWeight=throwPhase>0?T.MathUtils.smoothstep(throwPhase,0,.24)*(1-T.MathUtils.smoothstep(throwPhase,.83,1)):0;
      if(throwWeight){
        const swing=T.MathUtils.smoothstep(throwPhase,.30,.67);
        const follow=T.MathUtils.smoothstep(throwPhase,.67,1);
        const throwing=s===throwHand;
        const wrist=throwing?(throwPhase<=.67?V(ball.x+s*.015,ball.y-.09,ball.z-.065):V(s*.22,1.59,.575).lerp(V(s*.26,1.08,.46),follow)):shoulder.clone().add(V(s*.12,-.15,.36-.16*swing));
        target.lerp(wrist,throwWeight);
      }
      const posing=s===1&&photoGesture?photoWeight*(1-Math.max(reach,gather,blocking,transfer)):0;
      const restWeight=sit*rest*(1-filming)*(1-posing);
      const swipe=s>0?scroll*.025*Math.sin(time*5.8):0;
      const phoneGrip=phoneCenter.clone().addScaledVector(phoneRight,s*(.092-(s>0?scroll*.035:0))).addScaledVector(phoneUp,-.085+swipe).addScaledVector(phoneAim,-.025);
      const phoneHandWeight=filming*(s===-1?1:selfie?0:1-phoneCall);
      if(phoneCall>.001&&s===-1){

        phoneGrip.lerp(phoneCenter.clone().addScaledVector(phoneRight,.045).addScaledVector(phoneAim,.033).addScaledVector(phoneUp,-.109),phoneCall);
      }

      if(sit||standing||filming){
        const lap=V(s*.16,hip+.03,.40);
        const gesture=s===(spectator?.talkSide??1)?(spectator?.talkGesture??0)*(1-filming)*(1-rest):0;
        if(gesture)lap.lerp(V(s*.37,hip+.25,.38+.045*Math.sin(time*5)),gesture*.85);
        if(spectator?.typing){
          const tap=Math.sin(time*28+s*1.55);
          lap.lerp(V(s*(.087+.016*Math.sin(time*5)),spectator.keyboardY+.009*tap,spectator.keyboardZ+.015*Math.cos(time*7+s)),spectator.typing);
        }
        target.lerp(lap,sit);
        if(standing&&gesture)target.lerp(shoulder.clone().add(V(s*.22,-.27,.28)),gesture*.7);
        if(phoneHandWeight)target.lerp(phoneGrip,phoneHandWeight);
        if(selfie&&s===1&&spectator?.expression==='grin'&&!posing)target.lerp(shoulder.clone().add(V(.25,.25,.24)),filming*.85);
      }
      // Resting elbows are anchored on the actual solved knees. The forearm
      // reaches toward the chin, rather than floating in front of the chest.
      const elbowRest=knee.clone().add(V(s*.025,.055,-.015));
      const chin=V(s*.065,.025,.085).applyQuaternion(head.quaternion).add(head.position).applyQuaternion(body.quaternion).add(body.position);
      if(restWeight){
        const wrist=elbowRest.clone().add(chin.clone().sub(elbowRest).normalize().multiplyScalar(.28));
        target.lerp(wrist,restWeight);
      }
      if(stretch)target.lerp(foot.clone().add(V(0,.06,.02)),stretch);
      if(exhaustion)target.lerp(knee.clone().add(V(s*.035,.055,.045)),exhaustion);
      if(toeHop)target.copy(shoulder.clone().add(V(s*.07,-.56,.025)));
      const prop=spectator?.ballProp;
      if(prop&&s===(spectator.ballKind==='place'&&prop.x>0?1:-1)&&spectator.ballKind!=='kick'){
        const grip=prop.clone();
        if(spectator.ballKind==='spin')grip.add(V(0,-.17,0));
        else if(['ground-pickup','place'].includes(spectator.ballKind))grip.add(V(0,.11,0));
        else grip.setY(Math.max(.76,prop.y+.12));
        target.lerp(grip,1);
      }
      if(posing&&!prop)target.lerp(shoulder.clone().add(V(.20,.20,.28)),posing);
      const nudge=s===-1?(spectator?.nudge??0):0;
      if(nudge)target.lerp(shoulder.clone().add(V(-.13,-.13,.53)),nudge);
      const shove=spectator?.shove??0,force=spectator?.shoveStrength??0;
      if(shove&&(force>.4||s===spectator.shoveHand)){
        target.lerp(shoulder.clone().add(V(s*.06,-.04,.60)),shove);
      }
      const legacyFall=Math.min(1,Math.hypot(spectator?.fallX??0,spectator?.fallZ??0));
      if(legacyFall)target.lerp(shoulder.clone().add(V(s*.28,-.20,.30)),legacyFall);
      if(falling){
        const spread=fallKey([[0,0],[.18,1],[.40,.75],[.85,.18],[1,.12],[1.35,.1],[1.70,.30],[2,0]]);
        const brace=fallKey([[0,0],[.18,0],[.42,.55],[.76,1],[1,1],[1.30,.90],[1.56,.75],[1.85,.15],[2,0]]);
        target.lerp(shoulder.clone().add(V(s*.55,.02,.08)),spread);
        const supportZ=fallKey(forwardFall?[[0,.42],[.75,.79],[1,.86],[1.35,.53],[1.62,.28],[2,.08]]:
          [[0,-.18],[.75,-.53],[1,-.49],[1.22,-.30],[1.45,.30],[1.70,.25],[2,0]]);
        target.lerp(V(s*.30+fallSide*.10,.105,supportZ+fallSide*s*.08),brace);
      }
      if(hanging)target.lerp(V(s*.115,2.09,.20),hanging);
      if(s===1&&spectator?.leafletTarget)target.lerp(spectator.leafletTarget,spectator.leafletWeight??1);
      if(layupAir){
        const wrist=freeArm?shoulder.clone().add(V(s*.22,-.465,-.275)):
          underhand?V(ball.x+s*.132*Math.cos(roll),ball.y-.132*Math.sin(roll),ball.z-.09):
          V(ball.x+s*.035,ball.y-.145,ball.z-.075);
        target.lerp(wrist,layupAir);
      }
      const extension=dunkArm?T.MathUtils.lerp(1,T.MathUtils.clamp(target.distanceTo(shoulder)/.61,1,1.35),dunkMotion):1;
      // При звонке локоть остаётся у рёбер. Геометрия модели требует
      // поднимать плечевой сустав и ограничивать сгиб у самого уха.
      const receiver=s===-1?phoneCall*phoneHandWeight:0;
      fore.userData.callFit=receiver;
      if(receiver)shoulder.y+=.052*receiver;
      hand.position.copy(
        solve(
          arm,
          fore,
          shoulder,
          target,
          behindPush&&s===side?V(s*.85,-.35,-.84):freeArm?V(s*.52,-.22,-1):underhand?V(s*.36,-1,-.38):
          filming>.15?V(s*.85,-1,.10).lerp(V(-.16,-1,.26),s===-1?phoneCall:0):restWeight>.01?elbowRest.clone().sub(shoulder):nudge>.01?V(-.5,-1,0):call>.01?V(s*.85,-.38,.22):dunkArm?V(s*.65,-.7,.45):jumper&&gather>.1?V(s*.28,-1,-.12):receive?V(s*.85,-.65,.32):
              V(s*.36,-.48-.48*gather,-1+1.55*gather).lerp(runningPole,armRun*(1-Math.max(control,gather,contest,shield*reach))),
          0.33*extension-.042*receiver,
          0.28*extension+.04*receiver,
        ),
      );
      // Local +Z points along the fingers. At rest the palm faces the
      // thigh and the thumb points forward. The wrist follows the forearm.
      hand.rotation.set(Math.PI/2-.045,s*(Math.PI/2-.13),0,'YXZ');
      hand.quaternion.premultiply(fore.quaternion);
      if(spectator?.typing)hand.quaternion.slerp(new T.Quaternion().setFromEuler(new T.Euler(.13+.07*Math.sin(time*28+s*1.55),-s*.17,0)),spectator.typing);
      // Keep the wrist neutral and the loosely closed fingers aligned with
      // the forearm. No permanently bent-back "claw" during locomotion.
      if(armRun){
        const fingersAxis=V(0,-1,0).applyQuaternion(fore.quaternion).normalize();
        // Local -Y is the palm. At the forward peak it faces the ribs,
        // with the thumb upwards, while the wrist stays in line with the arm.
        const palmNormal=V(-s,.12*(1-forwardPump),.05).addScaledVector(fingersAxis,-V(-s,.12*(1-forwardPump),.05).dot(fingersAxis)).normalize();
        const y=palmNormal.negate(),x=y.clone().cross(fingersAxis).normalize();
        const neutral=new T.Quaternion().setFromRotationMatrix(new T.Matrix4().makeBasis(x,y,fingersAxis));
        hand.quaternion.slerp(neutral,armRun*(1-control));
      }
      const gripRotation=new T.Quaternion().setFromEuler(new T.Euler(
        .03+.52*beat,-s*(.14+.28*transfer),0));
      hand.quaternion.slerp(gripRotation,control);
      if(falling){
        const brace=fallKey([[0,0],[.18,0],[.72,1],[1.45,1],[1.85,0],[2,0]]);
        const fingersAxis=V(0,0,forwardFall?1:-1);
        const palm=new T.Quaternion().setFromUnitVectors(V(0,0,1),fingersAxis);
        hand.quaternion.slerp(palm,brace);
      }
      const release=new T.Quaternion().setFromEuler(new T.Euler(
        -.77+follow*(s<0?1.76:.59),-s*.45,0));
      if(jumper){
        const angle=s<0?-1.04+1.87*follow:-1.02+.23*guidePeak;
        release.setFromEuler(new T.Euler(angle,-s*.17,s>0?-1.31-.16*guidePeak:0,'YXZ'));
      }
      hand.quaternion.slerp(release,gather);
      if(behindPush&&s===side){
        const outward=hand.position.clone().sub(ball).normalize();
        const fingers=V(-s*.42,-.45,-1);
        fingers.addScaledVector(outward,-fingers.dot(outward)).normalize();
        const across=outward.clone().cross(fingers).normalize();
        const palm=new T.Quaternion().setFromRotationMatrix(new T.Matrix4().makeBasis(across,outward,fingers));
        hand.quaternion.slerp(palm,behindPush);
      }
      if(throwWeight&&s===throwHand){
        const swing=T.MathUtils.smoothstep(throwPhase,.30,.67);
        const palm=new T.Quaternion().setFromEuler(new T.Euler(-.9+1.6*swing,-s*.2,0));
        hand.quaternion.slerp(palm,throwWeight);
      }
      if(fakePush){const palm=new T.Quaternion().setFromEuler(new T.Euler(-.48,-s*.55,showSide*.12));hand.quaternion.slerp(palm,fakePush);}
      if(dunkArm){
        // Fingers point up along the ball before the release, then flex
        // down with the follow-through instead of bending the wrist backwards.
        const palm=new T.Quaternion().setFromEuler(new T.Euler(-1.04+1.65*dunkFollow,-s*.18,0));
        hand.quaternion.slerp(palm,dunkMotion);
      }
      const defend=new T.Quaternion().setFromEuler(new T.Euler(
        -Math.PI/2,-s*.12,Math.PI));
      hand.quaternion.slerp(defend,blocking);
      // Fingers follow the forearm toward the ball; palms face each other.
      if(receive){
        const fingersUp=ball.clone().sub(hand.position);
        fingersUp.x+=s*.09;
        fingersUp.y+=T.MathUtils.lerp(-.09,.10,T.MathUtils.smoothstep(ball.y,.25,.95));
        const z=fingersUp.normalize(),x=V(s,0,0).cross(z).normalize();
        if(x.lengthSq()>.001){
          const y=z.clone().cross(x);
          const palm=new T.Quaternion().setFromRotationMatrix(new T.Matrix4().makeBasis(x,y,z));
          hand.quaternion.slerp(palm,receive);
        }
      }
      if(call){
        const fingersUp=V(s*.13,1,.16).normalize();
        const palm=new T.Quaternion().setFromUnitVectors(V(0,0,1),fingersUp);
        hand.quaternion.slerp(palm,call);
      }
      if(sit||standing||filming){
        const relaxed=new T.Quaternion().setFromEuler(new T.Euler(-.08,s*.22,0));
        hand.quaternion.slerp(relaxed,sit);
        if(restWeight){
          const fingersUp=chin.clone().sub(hand.position).normalize();
          hand.quaternion.slerp(new T.Quaternion().setFromUnitVectors(V(0,0,1),fingersUp),restWeight);
        }
        if(phoneHandWeight){
          // Wrists remain below the phone; the fingers wrap around its
          // edges. Both palms face inward, with elbows below shoulders.
          const fingers=phoneUp.clone().addScaledVector(phoneRight,-s*.38).addScaledVector(phoneAim,.14).normalize();
          const normal=phoneRight.clone().multiplyScalar(-s);
          if(s===-1&&phoneCall>0){
            fingers.lerp(phoneUp.clone().addScaledVector(phoneRight,-.25).normalize(),phoneCall).normalize();
            normal.lerp(phoneAim,phoneCall).normalize();
          }
          const x=normal.cross(fingers).normalize(),y=fingers.clone().cross(x);
          hand.quaternion.slerp(new T.Quaternion().setFromRotationMatrix(new T.Matrix4().makeBasis(x,y,fingers)),phoneHandWeight);
        }
      }
      const leafletGripWeight=s===1&&spectator?.leafletTarget?(spectator.leafletWeight??1):0;
      if(leafletGripWeight){
        // Left-hand paper pinch: local -Y is the palm facing the printed
        // side, +Z the four fingers, inclined diagonally across the back.
        // Rotate from a horizontal sheet to a reading angle as it rises.
        const lift=spectator.leafletLift??1;
        const angle=T.MathUtils.lerp(0,1.30,lift);
        const normal=V(0,Math.cos(angle),-Math.sin(angle));
        const pageUp=V(0,Math.sin(angle),Math.cos(angle));
        const z=pageUp.multiplyScalar(.8).add(V(-.6,0,0));
        const y=normal.negate(),x=y.clone().cross(z).normalize();
        const grip=new T.Quaternion().setFromRotationMatrix(new T.Matrix4().makeBasis(x,y,z));
        hand.quaternion.slerp(grip,leafletGripWeight);
      }
      if(filming&&s===-1){
        // Device follows the solved wrist, not an unattainable IK target.
        // Its centre is held in the palm and remains attached during blends.
        primaryGrip=hand.position.clone().add(V(0,0,.086).applyQuaternion(hand.quaternion));
      }
      if(prop&&s===-1&&spectator.ballKind==='spin')hand.quaternion.setFromUnitVectors(V(0,0,1),V(0,1,0));
      if(nudge)hand.quaternion.slerp(new T.Quaternion().setFromUnitVectors(V(0,0,1),V(0,1,.12).normalize()),nudge);
      if(posing&&!prop){
        // Palm faces the camera, with fingers pointing up. Thumb-up uses
        // a sideways fist so the thumb, not the knuckles, points upward.
        const gestureRotation=new T.Quaternion().setFromEuler(new T.Euler(photoGesture==='thumb'?0:-Math.PI/2,spectator?.headYaw??0,photoGesture==='thumb'?-Math.PI/2:0,'YXZ'));
        hand.quaternion.slerp(gestureRotation,posing);
      }
      if(freeArm||underhand){
        // Local -Y is the palm normal, +Z runs along the index finger.
        const fingersAxis=freeArm?V(0,-1,0).applyQuaternion(fore.quaternion):V(0,0,1);
        const outer=freeArm?V(s,0,0):V(s*Math.cos(roll),-Math.sin(roll),0);
        const x=outer.cross(fingersAxis).normalize();
        const y=fingersAxis.clone().cross(x);
        hand.quaternion.slerp(new T.Quaternion().setFromRotationMatrix(new T.Matrix4().makeBasis(x,y,fingersAxis)),layupAir);
      }
      thumb.position.set(-s*.039,-.012,.055);
      thumb.rotation.set(0,-s*(.51+(underhand?.38*layupAir:0)),0);
      if(leafletGripWeight){
        // Oppose the thumb across the palm; its pad lies on the printed
        // face while the four extended fingers support the reverse.
        thumb.position.lerp(V(-.023,-.030,.084),leafletGripWeight);
        thumb.rotation.x=.30*leafletGripWeight;
        thumb.rotation.y=T.MathUtils.lerp(-s*.51,.55,leafletGripWeight);
      }
      if(jumper&&s>0)thumb.rotation.y=T.MathUtils.lerp(thumb.rotation.y,-1.35,guidePeak*gather);
      if(posing&&photoGesture==='thumb')thumb.rotation.y=T.MathUtils.lerp(-s*.51,-s*1.35,posing);
      const curl=.35*run*(1-Math.max(control,gather,push,blocking,contest,receive,call));
      for(const [i,{finger,tip}] of fingers.entries()){
        finger.rotation.x=(.14+i*.047+.55*curl)*(1-.9*call);
        tip.rotation.x=(.29+.88*curl)*(1-.9*call);
        if(underhand){
          finger.rotation.x*=1-.76*layupAir;
          tip.rotation.x*=1-.85*layupAir;
        }
        if(filming){
          finger.rotation.x=T.MathUtils.lerp(finger.rotation.x,.30+i*.045,filming);
          tip.rotation.x=T.MathUtils.lerp(tip.rotation.x,.48,filming);
          if(scroll&&s>0&&i===0){finger.rotation.x*=1-scroll;tip.rotation.x*=1-scroll;}
        }
        finger.rotation.y=s*(i-1.5)*.045;
        if(jumper){
          const weight=gather*(s>0?guidePeak:follow);
          finger.rotation.x=T.MathUtils.lerp(finger.rotation.x,s>0?.055:i===0?.02:.35,weight);
          tip.rotation.x=T.MathUtils.lerp(tip.rotation.x,s>0||i===0?.04:.55,weight);
          if(s>0)finger.rotation.y+=weight*(i-1.5)*.10;
        }
        if(posing&&!prop){
          const open=photoGesture==='victory'?i<2:photoGesture==='horns'?(i===0||i===3):false;
          finger.rotation.x=T.MathUtils.lerp(finger.rotation.x,open?.04:1.28,posing);
          tip.rotation.x=T.MathUtils.lerp(tip.rotation.x,open?.03:1.42,posing);
          if(photoGesture==='victory'&&i<2)finger.rotation.y=T.MathUtils.lerp(finger.rotation.y,(i===0?-.23:.23),posing);
        }
        if(prop&&s===-1&&spectator.ballKind==='spin'){
          finger.rotation.x=i===0?0:1.04;tip.rotation.x=i===0?0:1.18;
        }
        if(leafletGripWeight){
          finger.rotation.x=T.MathUtils.lerp(finger.rotation.x,.015+i*.009,leafletGripWeight);
          finger.rotation.y=T.MathUtils.lerp(finger.rotation.y,(i-1.5)*.018,leafletGripWeight);
          tip.rotation.x=T.MathUtils.lerp(tip.rotation.x,.025+i*.012,leafletGripWeight);
        }
      }
    }
    if(phone.visible&&primaryGrip){
      // Keep orientation independent of position to aim the rear/front lens.
      // Correct the centre to the actual grip and then recompute the lens.
      phone.position.copy(primaryGrip).addScaledVector(phoneRight,.032).lerp(phoneCenter,phoneCall*filming);
      if(phoneCall<.001&&(selfie||spectator?.phoneLook)){
        const target=selfie?(spectator?.phoneLook??head.position.clone().applyQuaternion(body.quaternion).add(body.position)):spectator.phoneLook;
        const axis=target.clone().sub(phone.position).normalize().multiplyScalar(selfie?-1:1);
        const right=V(0,1,0).cross(axis).normalize();
        if(right.lengthSq()>.001)phone.quaternion.setFromRotationMatrix(new T.Matrix4().makeBasis(right,axis.clone().cross(right).normalize(),axis));
      }
    }
    if(spectator?.gazeLocal||(spectator?.gazePhone&&phone.visible)){
      const target=spectator.gazePhone?phone.position.clone():spectator.gazeLocal.clone();
      target.sub(body.position).applyQuaternion(body.quaternion.clone().invert());
      const eyes=head.position.clone().add(V(0,.115,.08));
      const direction=target.sub(eyes);
      if(direction.lengthSq()>.0001){
        head.rotation.y=T.MathUtils.clamp(Math.atan2(direction.x,direction.z),-Math.PI/3,Math.PI/3);
        head.rotation.x=T.MathUtils.clamp(-Math.atan2(direction.y,Math.hypot(direction.x,direction.z)),-.85,.85);
        flexNeck();syncHead();
      }
    }
    for(const deform of bends)deform();
  }
  const arms=new Set(limbs.flatMap(({fore,hand,armSkin})=>[fore,hand,armSkin]));
  return { root, pose, head, phone,setDetail,get detail(){return currentDetail;},mergedCalls,get headLoading(){return headLoading&&wantsHead();},releaseGraphics(){
    released=true;clearTimeout(headTimer);faceMode?.listeners.delete(refreshHead);
    botHead?.dispose();botHead=null;setDetail('full');lowSphere?.dispose();
  },setNumber(value){numberPatches.forEach(draw=>draw(value));},
    leafletGrip(){
      root.updateMatrixWorld(true);
      const hand=limbs[1].hand;
      // The paper plane lies at local y=-.022: palm/fingers behind it,
      // thumb pad in front. Transform the plane normal correctly even for
      // athletes with different height and width scales.
      const point=hand.localToWorld(V(-.012,-.022,.112));
      const normal=V(0,-1,0).applyMatrix3(new T.Matrix3().getNormalMatrix(hand.matrixWorld)).normalize();
      const pageUp=V(-.6,0,.8).transformDirection(hand.matrixWorld);
      const right=pageUp.clone().cross(normal).normalize();
      return {point,normal,up:normal.clone().cross(right).normalize(),right};
    },
    spinTip(){root.updateMatrixWorld(true);return limbs[0].fingers[0].tip.localToWorld(V(0,0,.076*.56));},
    firstPerson(value){
    firstPersonView=!!value;
    head.visible=!value;
  } };
}
