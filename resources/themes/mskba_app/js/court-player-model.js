// Orthographic or perspective. Local +Z is forward, units are metres.
import * as T from "three";
import {wrapTexture} from './court-appearance.js';

const V = (...xyz) => new T.Vector3(...xyz),
  up = V(0, 1, 0),
  tau = Math.PI * 2;
// Distances in unscaled model metres, phase in full left/right cycles.
export const strideLength = run => 1.34 + .82 * run;
export const supportPhase = .35;
export function createPlayer(number,trim,style={},assets={}) {
  const {figure,kit,outfitFigure}=assets;
  const skin=figure?.skin||({porcelain:'#f3d4c2',light:'#e6b494',warm:'#bc7956',tan:'#ae6740',brown:'#86462e',deep:'#512b21'}[style.skin_tone]||'#9c5336');
  const hair=figure?.hair||({black:'#1f1b1b',dark_brown:'#39261e',brown:'#67402c',blond:'#c89c68',ginger:'#a7502d',gray:'#b0adb0'}[style.hair_color]||'#201c22');
  const cloth=kit?.primary||outfitFigure?.cloth||figure?.cloth||({mskba_light:'#e7edf4',street_black:'#18191d',city_night:'#382965'}[style.uniform_kit]||['#172842','#2455ab','#16734c','#9c3546'][number-1]||'#172842');
  const white='#f7f4e9';
  const shoes=figure?.shoes||({black:'#191a20',gray:'#888d94',blue:'#2552b5',red:'#c32928',green:'#16734c',orange:'#dc651e',yellow:'#f8be1b',multicolor:'#6659d1'}[style.shoes]||white);
  const accessories=style.attributes||[];
  // A raster teammate outfit contains the owner's baked-in number. Use its
  // sampled colours, not its lettering, when no editable kit exists.
  const dressed=!!(kit||figure||outfitFigure&&!style.gameNumber);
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
  function form(parent, color, rows, part=null) {
    const pos = [],
      idx = [],
      N = part==='head' ? 56 : part ? 32 : 16;
    for (let [j, [y, w, d, z = 0]] of rows.entries()) {
      for (let i = 0; i < N; i++) {
        const a = (tau * i) / N;
        const temple=part==='head'?1+((figure.temples??1)-1)*.65*Math.exp(-(((y-.14)/.047)**2)):1;
        const x=w*temple*Math.sin(a);
        const front=Math.cos(a);
        let depth=z+d*front;
        if(part==='head'&&front<0){
          depth-=.012*front*front*Math.exp(-(((y-.117)/.065)**2));
        }
        if(part==='head'&&front>0){
          const eye=.23-.233*figure.eye;
          const bump=(u,v,s,t)=>Math.exp(-(((Math.abs(x)-u)/s)**2)-(((y-v)/t)**2));
          depth+=front*(.013*bump(0,eye-.019,.014,.036)
            +.012*bump(0,eye-.038,.019,.016)
            -.006*bump(.036,eye,.021,.014)
            +.007*bump(.036,eye+.018,.031,.011)
            +.009*bump(.052,eye-.024,.029,.022)
            +.006*bump(0,.044,.032,.011));
        }
        // Let the jaw project in front while the occiput flows into the nape.
        if(part==='head'&&y>=-.003&&y<.064){
          const nape=T.MathUtils.smoothstep(-front,-.08,.88);
          const f=T.MathUtils.smoothstep(y,-.003,.064);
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
    if(!part)return mesh(parent,g,color);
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
        uv.push((rear? .75 : .25)+(rear?-1:1)*x*.248,(pos[index*3+1]-min)/height);
      }
    }
    wrap.setAttribute('uv',new T.Float32BufferAttribute(uv,2));
    g.dispose();
    const map=wrapTexture(part,color,part==='jersey'||part.startsWith('shorts')?(style.gameNumber&&!kit?null:outfitFigure||figure):figure,kit,hair);
    return add(parent,new T.Mesh(wrap,new T.MeshStandardMaterial({map,roughness:.84,side:T.DoubleSide})));
  }
  const body = add(root, new T.Group());
  form(body, cloth, [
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
  ],dressed?'jersey':null);
  // Overlapping waistband bridges the independent hip and torso rotations.
  form(body,cloth,[[-.103,.153,.095],[-.046,.179,.118],[.016,.186,.134],[.063,.17,.126]]);
  form(body,cloth,[[.032,.191,.139],[.053,.188,.139],[.066,.181,.136]]);
  if(!dressed)form(body, white, [
    [0.543, 0.152, 0.1],
    [0.552, 0.14, 0.098],
    [0.568, 0.08, 0.075],
  ]);
  if(!figure)form(body, skin, [
    [.533,.112,.082], [.561,.079,.073], [.579,.071,.066],
    [.613,.062,.062], [.652,.061,.065], [.681,.066,.071], [.703,.06,.062],
  ]);
  const head = add(body, new T.Group(), 0, .619, .019);
  const jaw=figure?.jaw??.91;
  // The underside narrows towards the chin. Posterior rows roll into
  // the neck instead of ending in a horizontal disk below the skull.
  const skull = form(head, skin, [
    ...(figure ? [[-.096,.106,.08,-.019],[-.061,.082,.071,-.019],
      [-.046,.072,.067,-.019],[-.024,.068,.067,-.019],
      [-.013,.064,.067,-.016],[-.008,.063,.071,-.011],
      [-.005,.062,.078,-.004]] : []),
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
  ],figure?'head':null);
  // Skin the throat between the collar and the head. Only the neck
  // vertices need updating, even when body mass changes head scale.
  const neck=[],inverse=new T.Matrix4(),point=V();
  if(figure){
    const {position,normal}=skull.geometry.attributes;
    for(let i=0;i<position.count;i++){
      const rest=V().fromBufferAttribute(position,i);
      if(rest.y>=.006)continue;
      neck.push({i,rest,n:V().fromBufferAttribute(normal,i),weight:1-T.MathUtils.smoothstep(rest.y,-.061,.006)});
    }
  }
  function flexNeck(){
    if(!neck.length)return;
    head.updateMatrix();inverse.copy(head.matrix).invert();
    const {position,normal}=skull.geometry.attributes;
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
    const smile=kind==='smile'||kind==='grin',surprise=kind==='surprise',serious=kind==='serious';
    if(facialFeatures.mouth){
      const mouth=facialFeatures.mouth;
      mouth.scale.set(smile?.035:surprise?.013:.027,surprise?.013:smile?.008:.0035,.004);
      mouth.position.y=smile?.046:surprise?.037:.043;
      smileCorners.forEach(o=>o.visible=smile);
      teeth.visible=kind==='grin';
      facialFeatures.eyes.forEach(o=>o.scale.y=surprise?.009:smile?.0035:.005);
      facialFeatures.brows.forEach(({o,s})=>{o.position.y=surprise?.132:serious?.113:.12;o.rotation.z=serious?-s*.31:s*.13;});
    }
    if(faceVertices.length){
      const pos=skull.geometry.attributes.position,eye=.23-.233*figure.eye;
      for(const {i,x,y,z} of faceVertices){
        const mouth=Math.exp(-(((y-.044)/.025)**2))*Math.exp(-((x/.065)**2));
        const outer=Math.min(1,Math.abs(x)/.04);
        const brow=Math.exp(-(((y-eye-.022)/.019)**2))*Math.exp(-(((Math.abs(x)-.038)/.037)**2));
        const dy=mouth*(smile?.012*outer:surprise?-.009*(1-outer):0)+brow*(surprise?.009:serious?-.007*(1-outer):0);
        pos.setXYZ(i,x*(1+(smile?.07:surprise?-.09:0)*mouth),y+dy,z);
      }
      pos.needsUpdate=true;
    }
  }
  const smileCorners=[],teeth=oval(head,'#eee4da',0,.046,.120,.021,.003,.002);
  teeth.visible=false;
  if(!figure){
    if(style.hairstyle!=='male_bald'){
      oval(head, hair, 0, 0.175, -0.012, 0.101, 0.072, 0.118);
      oval(head, hair, 0, 0.124, -0.054, 0.097, 0.083, 0.072);
    }
    oval(head, skin, 0, 0.087, 0.114, 0.017, 0.024, 0.019);
    facialFeatures.mouth=oval(head, 0x522d27, 0, 0.043, 0.115, 0.029, 0.004, 0.004);
    for(const s of [-1,1]){
      const corner=oval(head,0x522d27,s*.025,.049,.112,.011,.003,.003);
      corner.rotation.z=s*.48;corner.visible=false;smileCorners.push(corner);
    }
    for (let s of [-1, 1]) {
        facialFeatures.eyes.push(oval(head,hair,s*.037,.106,.106,.014,.005,.006));
        const brow=oval(head,hair,s*.038,.12,.105,.023,.005,.006);
        brow.rotation.z=s*.13;facialFeatures.brows.push({o:brow,s});
    }
    if(!style.hairstyle||style.hairstyle.endsWith('_curls')){
      const curls = add(
        head,
        new T.InstancedMesh(
          new T.SphereGeometry(1, 10, 7),
          materials.get(hair),
          42,
        ),
      );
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
    }
    if(['short_beard','full_beard','goatee'].includes(style.facial_hair))
      oval(head,hair,0,.017,.066,.059,.03,.044);
  }
  for(const s of [-1,1])oval(head,skin,s*.088,.092,-.002,.013,.028,.018);
  if(style.hairstyle?.startsWith('female_')){
    const pony=style.hairstyle==='female_ponytail';
    oval(head,hair,0,.116,-.059,.098,.105,.068);
    oval(head,hair,0,.065,-.132,pony ? .042 : .089,pony ? .122 : .101,.043).rotation.x=.4;
  }
  if(accessories.includes('headband')&&!figure)
    form(head,trim,[[.135,.098,.116,.003],[.165,.098,.114,.002]]);
  const numberPatches=[];
  // Imported outfit artwork may already contain lettering and numbers.
  // Never paint a second number on top of it. Explicitly numberless kit
  // designs and the procedural jersey still accept a gameplay number.
  if(kit?kit.numberEnabled===false:!dressed)for (let s of [-1, 1]) {
    const canvas = document.createElement("canvas");
    canvas.width = canvas.height = 256;
    const ctx = canvas.getContext("2d");
    const tex = new T.CanvasTexture(canvas);
    tex.colorSpace = T.SRGBColorSpace;
    const draw=value=>{
      ctx.clearRect?.(0,0,256,256);
      if(dressed){ctx.fillStyle=cloth;ctx.fillRect?.(12,48,232,185);}
      ctx.fillStyle=new T.Color(cloth).getHSL({h:0,s:0,l:0}).l>.60?'#172842':'#fff9eb';
      ctx.textAlign="center";
      if(!dressed){ctx.font="bold 42px Arial";ctx.fillText("MSKBA",128,46);}
      ctx.font="bold 175px Arial";ctx.fillText(String(value).padStart(2,'0'),128,211);
      tex.needsUpdate=true;
    };
    numberPatches.push(draw);draw(number);
    const patch = new T.PlaneGeometry(0.178, 0.192, 16, 16);
    const vertices = patch.attributes.position;
    for (let i = 0; i < vertices.count; i++) {
      const x = vertices.getX(i),
        y = vertices.getY(i) + 0.355;
      const f = Math.min(1, (y - 0.26) / 0.14);
      const depth = 0.12 + 0.023 * f - 0.007 * Math.max(0, (y - 0.4) / 0.067);
      vertices.setXYZ(
        i,
        s * x,
        y,
        0.01 * f +
          s * (depth * Math.sqrt(1 - (x / (0.17 + 0.042 * f)) ** 2) + 0.003),
      );
    }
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
  function joint(upper,lower,rows){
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
          else v.addScaledVector(y>0?a:b,y);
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
      [-0.362, 0.108, 0.117],
      [-0.31, 0.109, 0.123],
      [-0.12, 0.113, 0.126],
      [0.014, 0.095, 0.115],
      [0.039, 0.068, 0.094],
    ],dressed?'shorts'+s:null);
    form(thigh, trim, [
      [-0.364, 0.111, 0.121],
      [-0.349, 0.112, 0.123],
    ]);
    if(!dressed)form(thigh, white, [
      [-0.333, 0.111, 0.122],
      [-0.326, 0.111, 0.123],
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
    ]);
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
    const thumb=oval(hand,skin,-s*.039,-.012,.055,.014,.015,.04);thumb.rotation.y=-s*.51;
    return { s, thigh, shin, shoe, arm, fore, hand, fingers, thumb, armSkin };
  });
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
  const flash=add(phone,new T.PointLight(0xfff6e5,0,3),.023,.053,.035);
  const flashMark=mesh(phone,new T.SphereGeometry(.016,8,6),'#fff9e8',.023,.053,.015);
  flashMark.material=new T.MeshBasicMaterial({color:0xffffff,toneMapped:false});
  phone.visible=false;flashMark.visible=false;
  function pose({
    time,spectator=null,passSignal=0,pickupGrip=0,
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
    run = 0, shield = 0, side = -1, transfer = 0, leg = 0, drive = 0, spin = 0, spinSide = 0, steps=0, approach=0, groundTravel=0, scoop=false, air=0, dunk = false, dunkHand=0, dunkGather=0, dunkLeg=-1, dunkHop=0, dunkMotion=0, dunkFollow=0, contest = 0, blocking = 0,
  }) {
    bend=Math.max(bend,spectator?.pickupBend??0);
    const cycle = tau * stride,
      breath = Math.sin(time * 3);
    const standing=spectator?.standing??0,wallLean=spectator?.wallLean??0;
    const sit=spectator?.sit??0,rest=spectator?.rest??0,filming=spectator?.phone??0,talk=spectator?.talk??0;
    const running=run*walking*Math.max(0,longitudinal)*(1-sit)*(1-Math.max(contest,transfer,bend,dunkMotion,spin));
    const lean=(.012+.084*reach+.15*contest+.06*dip+.91*bend+.016*beat+.16*transfer)*(1-running)*(1-sit)+running*(.175+.045*reach)+sit*(.13+.83*rest)-wallLean*.075;
    // At right foot contact the right hip leads and the right shoulder trails.
    const twist=running*Math.cos(cycle+.42);
    const pelvicYaw=-.105*twist;
    const shoulderYaw=.182*twist*(1-.38*reach);
    // At rest the ankles sit 9.5 cm above the floor. Leave a small knee
    // bend, then lower the pelvis only under load or during weight transfer.
    const hip=T.MathUtils.lerp(1.011-.115*dip-.044*reach-(.423+.106*pickupGrip)*bend-.043*walking
      -.026*walking*(1-run)*Math.cos(2*cycle)-.016*beat+.0015*breath-.042*run*walking
      -.114*transfer-.095*contest-.100*spin-.024*running*Math.cos(2*(cycle-.91)),(spectator?.hip??.64),sit);
    body.position.set(
      -.021*walking*Math.sin(cycle)+side*.028*reach+.032*lateral*walking,
      hip,
      -.052*reach*(1-running)-.168*bend+.025*running-wallLean*.075,
    );
    body.rotation.set(
      lean,
      shoulderYaw+.105*walking*(1-running)*Math.cos(cycle)*longitudinal-side*.095*reach*(1-running)+.17*lateral*walking,
      -.023*walking*Math.sin(cycle)-.036*twist-.055*lateral*walking,
      "YXZ",
    );
    head.rotation.y=-body.rotation.y*.8;
    head.rotation.z=-body.rotation.z*.65;
    head.rotation.x = -lean * 0.75 + 0.04 * reach + 0.28 * bend - 0.33 * gather;
    if(sit||standing){
      head.rotation.y+=(spectator?.headYaw??0)*Math.max(sit,standing);
      head.rotation.x+=rest*.65+(spectator?.headDown??0)+Math.sin(time*5.2)*talk*.045;
    }
    expressFace(spectator?.expression??'neutral');
    const selfie=!!spectator?.selfie;
    const photoGesture=spectator?.photoGesture,photoWeight=spectator?.photoGestureWeight??0;
    phone.visible=filming>.12;
    flash.intensity=filming>.7?(spectator?.flash??0)*7:0;
    flashMark.visible=flash.intensity>0;
    const scroll=spectator?.scroll??0,show=spectator?.showPhone??0;
    const phoneShowSide=spectator?.showSide??1;
    const phoneYaw=T.MathUtils.lerp(T.MathUtils.clamp(spectator?.phoneYaw??0,-1.45,1.45),phoneShowSide*-.85,show)*(1-scroll);
    const phonePitch=T.MathUtils.lerp(T.MathUtils.clamp(spectator?.phonePitch??0,-.75,.65),-.72,Math.max(scroll,show*.65));
    const phoneCenter=selfie?V(-.18,hip+.64,.54):V(Math.sin(phoneYaw)*.17+show*phoneShowSide*.10,hip+.48-.20*Math.max(scroll,show*.55),.36);
    const phoneAim=V(Math.sin(phoneYaw)*Math.cos(phonePitch),Math.sin(phonePitch),Math.cos(phoneYaw)*Math.cos(phonePitch));
    if(selfie)phoneAim.set(0,0,1);
    else if(spectator?.phoneLook&&filming>.12)phoneAim.copy(spectator.phoneLook).sub(phoneCenter).normalize();
    const phoneRight=V(0,1,0).cross(phoneAim).normalize();
    if(phoneRight.lengthSq()<.001)phoneRight.set(1,0,0);
    const phoneUp=phoneAim.clone().cross(phoneRight).normalize();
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
      foot.y+=.075*airborne;
      foot.z-=(.095+.035*s)*airborne;
      // In local coordinates -X is the right side. Hold a planted foot
      // still in world space while the pelvis passes over it.
      if(steps){
        const right=s<0;
        const swing=right?T.MathUtils.clamp(approach/.29,0,1):T.MathUtils.clamp((approach-.41)/.36,0,1);
        const push=right?T.MathUtils.smoothstep(approach,.53,.98):0;
        const plant=right?.42:.89;
        const z=T.MathUtils.clamp((plant-approach)*groundTravel,-.37,.37);
        const from=right?-.23:T.MathUtils.clamp((.14-approach)*groundTravel,-.32,.25);
        const strideZ=T.MathUtils.lerp(from,z,T.MathUtils.smoothstep(swing,0,1));
        foot.lerp(V(s*.105,.095+.19*Math.sin(Math.PI*swing)+.23*push,
          T.MathUtils.lerp(strideZ,.16,push)),steps);
      }
      if(dunkHop)foot.lerp(V(s*.13,.095+.21*dunkHop,-.16*dunkHop),dunkHop);
      if(dunk&&dunkMotion&&!dunkHop){const lead=s===dunkLeg;foot.lerp(V(s*.105,.095+(lead?.30:.12)*dunkMotion,lead?.23:-.20),dunkMotion*.85);}
      if(spin){
        // Pivot on the inside foot; the free foot sweeps behind the body.
        const pivot=s===spinSide;
        foot.lerp(V(s*(pivot?.07:.23),.095+(pivot?0:.15*spin),pivot?.055:-.28*spin),spin);
      }
      if(sit)foot.lerp(V(s*.14,.095,.49),sit);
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
      if(steps)shoe.rotation.x*=1-steps;
      if(air>0)shoe.rotation.x+=.38*Math.sin(Math.PI*air/2);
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
        grip.lerp(wrist, extend);
        target.lerp(grip, gather);
      }
      const dunkArm=dunk&&dunkMotion>0&&(dunkHand===0||s===dunkHand);
      if(dunk&&dunkMotion){
        if(dunkArm){
          const wrist=V(ball.x+s*(dunkHand===0?.095:.035),ball.y-(scoop?.13:.185),ball.z-(scoop?.125:.09));
          wrist.y-=.03*dunkFollow;
          target.lerp(wrist,dunkMotion);
        }else{
          target.lerp(V(s*.31,hip+.28,.08),dunkMotion);
        }
      }
      if(push)target.lerp(V(s*.135,1.29,.62),push);
      if(fakePush)target.lerp(V(ball.x+s*.105,ball.y-.075,ball.z-.055),fakePush);
      if(behindPush&&s===side)target.lerp(V(s*.43,hip+.13,-.25),behindPush);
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
      const posing=s===1&&photoGesture?photoWeight*(1-Math.max(reach,gather,blocking,transfer)):0;
      const restWeight=sit*rest*(1-filming)*(1-posing);
      const swipe=s>0?scroll*.025*Math.sin(time*5.8):0;
      const phoneGrip=phoneCenter.clone().addScaledVector(phoneRight,s*(.092-(s>0?scroll*.035:0))).addScaledVector(phoneUp,-.085+swipe).addScaledVector(phoneAim,-.025);

      if(sit||standing||filming){
        const lap=V(s*.16,hip+.03,.40);
        const gesture=s===(spectator?.talkSide??1)?(spectator?.talkGesture??0)*(1-filming)*(1-rest):0;
        if(gesture)lap.lerp(V(s*.37,hip+.25,.38+.045*Math.sin(time*5)),gesture*.85);
        target.lerp(lap,sit);
        if(standing&&gesture)target.lerp(shoulder.clone().add(V(s*.22,-.27,.28)),gesture*.7);
        if(filming&&(!selfie||s===-1))target.lerp(phoneGrip,filming);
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
      const prop=spectator?.ballProp;
      if(prop&&s===-1&&spectator.ballKind!=='kick'){
        const grip=prop.clone();
        if(spectator.ballKind==='spin')grip.add(V(0,-.17,0));
        else if(spectator.ballKind==='ground-pickup')grip.add(V(0,.11,0));
        else grip.setY(Math.max(.76,prop.y+.12));
        target.lerp(grip,1);
      }
      if(posing&&!prop)target.lerp(shoulder.clone().add(V(.20,.20,.28)),posing);
      const nudge=s===-1?(spectator?.nudge??0):0;
      if(nudge)target.lerp(shoulder.clone().add(V(-.13,-.13,.53)),nudge);
      hand.position.copy(
        solve(
          arm,
          fore,
          shoulder,
          target,
          filming>.15?V(s*.85,-1,.10):restWeight>.01?elbowRest.clone().sub(shoulder):nudge>.01?V(-.5,-1,0):call>.01?V(s*.85,-.38,.22):dunkArm?V(s*.65,-.7,.45):receive?V(s*.85,-.65,.32):
              V(s*.36,-.48-.48*gather,-1+1.55*gather).lerp(runningPole,armRun*(1-Math.max(control,gather,contest,shield*reach))),
          0.33,
          0.28,
        ),
      );
      // Local +Z points along the fingers. At rest the palm faces the
      // thigh and the thumb points forward. The wrist follows the forearm.
      hand.rotation.set(Math.PI/2-.045,s*(Math.PI/2-.13),0,'YXZ');
      hand.quaternion.premultiply(fore.quaternion);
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
      const release=new T.Quaternion().setFromEuler(new T.Euler(
        -.77+follow*(s<0?1.76:.59),-s*.45,0));
      hand.quaternion.slerp(release,gather);
      if(fakePush){const palm=new T.Quaternion().setFromEuler(new T.Euler(-.48,-s*.55,showSide*.12));hand.quaternion.slerp(palm,fakePush);}
      if(dunkArm){
        // Fingers point up along the ball before the release, then flex
        // down with the follow-through instead of bending the wrist backwards.
        const palm=new T.Quaternion().setFromEuler(new T.Euler(scoop?-.45-.62*dunkFollow:-1.04+1.65*dunkFollow,-s*.18,scoop?s*Math.PI:0));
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
        if(filming&&(!selfie||s===-1)){
          // Wrists remain below the phone; the fingers wrap around its
          // edges. Both palms face inward, with elbows below shoulders.
          const fingers=phoneUp.clone().addScaledVector(phoneRight,-s*.38).addScaledVector(phoneAim,.14).normalize();
          const normal=phoneRight.clone().multiplyScalar(-s);
          const x=normal.cross(fingers).normalize(),y=fingers.clone().cross(x);
          hand.quaternion.slerp(new T.Quaternion().setFromRotationMatrix(new T.Matrix4().makeBasis(x,y,fingers)),filming);
        }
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
      thumb.rotation.set(0,-s*.51,0);
      if(posing&&photoGesture==='thumb')thumb.rotation.y=T.MathUtils.lerp(-s*.51,-s*1.35,posing);
      const curl=.35*run*(1-Math.max(control,gather,push,blocking,contest,receive,call));
      for(const [i,{finger,tip}] of fingers.entries()){
        finger.rotation.x=(.14+i*.047+.55*curl)*(1-.9*call);
        tip.rotation.x=(.29+.88*curl)*(1-.9*call);
        if(filming){
          finger.rotation.x=T.MathUtils.lerp(finger.rotation.x,.30+i*.045,filming);
          tip.rotation.x=T.MathUtils.lerp(tip.rotation.x,.48,filming);
          if(scroll&&s>0&&i===0){finger.rotation.x*=1-scroll;tip.rotation.x*=1-scroll;}
        }
        finger.rotation.y=s*(i-1.5)*.045;
        if(posing&&!prop){
          const open=photoGesture==='victory'?i<2:photoGesture==='horns'?(i===0||i===3):false;
          finger.rotation.x=T.MathUtils.lerp(finger.rotation.x,open?.04:1.28,posing);
          tip.rotation.x=T.MathUtils.lerp(tip.rotation.x,open?.03:1.42,posing);
          if(photoGesture==='victory'&&i<2)finger.rotation.y=T.MathUtils.lerp(finger.rotation.y,(i===0?-.23:.23),posing);
        }
        if(prop&&s===-1&&spectator.ballKind==='spin'){
          finger.rotation.x=i===0?0:1.04;tip.rotation.x=i===0?0:1.18;
        }
      }
    }
    if(phone.visible&&primaryGrip){
      // Keep orientation independent of position to aim the rear/front lens.
      // Correct the centre to the actual grip and then recompute the lens.
      phone.position.copy(primaryGrip).addScaledVector(phoneRight,.032);
      if(selfie||spectator?.phoneLook){
        const target=selfie?(spectator?.phoneLook??head.position.clone().applyQuaternion(body.quaternion).add(body.position)):spectator.phoneLook;
        const axis=target.clone().sub(phone.position).normalize().multiplyScalar(selfie?-1:1);
        const right=V(0,1,0).cross(axis).normalize();
        if(right.lengthSq()>.001)phone.quaternion.setFromRotationMatrix(new T.Matrix4().makeBasis(right,axis.clone().cross(right).normalize(),axis));
      }
    }
    for(const deform of bends)deform();
  }
  const arms=new Set(limbs.flatMap(({arm,fore,hand,armSkin})=>[arm,fore,hand,armSkin]));
  return { root, pose, head, phone,setNumber(value){numberPatches.forEach(draw=>draw(value));},
    spinTip(){root.updateMatrixWorld(true);return limbs[0].fingers[0].tip.localToWorld(V(0,0,.076*.56));},
    firstPerson(value){
    for(const child of root.children)child.visible=!value||arms.has(child);
  } };
}
