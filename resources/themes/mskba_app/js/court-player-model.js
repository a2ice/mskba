// Orthographic or perspective. Local +Z is forward, units are metres.
import * as T from "three";
import {wrapTexture} from './court-appearance.js';

const V = (...xyz) => new T.Vector3(...xyz),
  up = V(0, 1, 0),
  tau = Math.PI * 2;
export function createPlayer(number,trim,style={},assets={}) {
  const {figure,kit}=assets;
  const skin=figure?.skin||({porcelain:'#f3d4c2',light:'#e6b494',warm:'#bc7956',tan:'#ae6740',brown:'#86462e',deep:'#512b21'}[style.skin_tone]||'#9c5336');
  const hair=figure?.hair||({black:'#1f1b1b',dark_brown:'#39261e',brown:'#67402c',blond:'#c89c68',ginger:'#a7502d',gray:'#b0adb0'}[style.hair_color]||'#201c22');
  const cloth=kit?.primary||figure?.cloth||({mskba_light:'#e7edf4',street_black:'#18191d',city_night:'#382965'}[style.uniform_kit]||['#172842','#2455ab','#16734c'][number-1]);
  const white='#f7f4e9';
  const shoes=figure?.shoes||({black:'#191a20',gray:'#888d94',blue:'#2552b5',red:'#c32928',green:'#16734c',orange:'#dc651e',yellow:'#f8be1b',multicolor:'#6659d1'}[style.shoes]||white);
  const accessories=style.attributes||[];
  const dressed=!!(kit||figure);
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
      N = part ? 32 : 16;
    for (let [j, [y, w, d, z = 0]] of rows.entries()) {
      for (let i = 0; i < N; i++) {
        const a = (tau * i) / N;
        const x=w*Math.sin(a);
        const bridge=part==='head'&&Math.cos(a)>0
          ? .021*Math.exp(-((x/.018)**2)-(((y-.085)/.031)**2)) : 0;
        pos.push(x,y,z+d*Math.cos(a)+bridge);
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
    const min=rows[0][0],height=rows[rows.length-1][0]-min;
    const radius=Math.max(...rows.map(row=>row[1]));
    for(let i=0;i<idx.length;i+=3){
      const rear=idx.slice(i,i+3).reduce((sum,n)=>sum+Math.cos(tau*n/N),0)<0;
      for(const index of idx.slice(i,i+3)){
        const x=pos[index*3]/radius;
        uv.push((rear? .75 : .25)+(rear?-1:1)*x*.248,(pos[index*3+1]-min)/height);
      }
    }
    wrap.setAttribute('uv',new T.Float32BufferAttribute(uv,2));
    g.dispose();
    const map=wrapTexture(part,color,figure,kit,hair);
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
    [0.525, 0.19, 0.107],
    [0.561, 0.11, 0.088],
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
  form(body, skin, [
    [0.551, 0.066, 0.062],
    [0.624, 0.058, 0.058, 0.003],
    [0.682, 0.057, 0.061, 0.004],
  ]);
  const head = add(body, new T.Group(), 0, 0.624, 0.026);
  form(head, skin, [
    [-0.003, 0.039, 0.045, 0.066],
    [0.02, 0.067, 0.077, 0.039],
    [0.067, 0.088, 0.1, 0.016],
    [0.085, 0.091, 0.105, 0.012],
    [0.115, 0.094, 0.108, 0.006],
    [0.163, 0.09, 0.104],
    [0.203, 0.069, 0.081],
    [0.223, 0.041, 0.052],
    [0.23, 0.009, 0.012],
  ],figure?'head':null);
  if(!figure){
    if(style.hairstyle!=='male_bald'){
      oval(head, hair, 0, 0.175, -0.012, 0.101, 0.072, 0.118);
      oval(head, hair, 0, 0.124, -0.054, 0.097, 0.083, 0.072);
    }
    oval(head, skin, 0, 0.087, 0.114, 0.017, 0.024, 0.019);
    oval(head, 0x522d27, 0, 0.043, 0.115, 0.029, 0.004, 0.004);
    for (let s of [-1, 1]) {
        oval(head, hair, s * 0.037, 0.106, 0.106, 0.014, 0.005, 0.006);
        oval(head, hair, s * 0.038, 0.12, 0.105, 0.023, 0.005, 0.006).rotation.z =
          s * 0.13;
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
  for(const s of [-1,1])oval(head,skin,s*.091,.086,-.002,.016,.03,.021);
  if(style.hairstyle?.startsWith('female_')){
    const pony=style.hairstyle==='female_ponytail';
    oval(head,hair,0,.116,-.059,.098,.105,.068);
    oval(head,hair,0,.065,-.132,pony ? .042 : .089,pony ? .122 : .101,.043).rotation.x=.4;
  }
  if(accessories.includes('headband')&&!figure)
    form(head,trim,[[.135,.098,.116,.003],[.165,.098,.114,.002]]);
  if(!dressed)for (let s of [-1, 1]) {
    const canvas = document.createElement("canvas");
    canvas.width = canvas.height = 256;
    const ctx = canvas.getContext("2d");
    ctx.fillStyle = "#fff9eb";
    ctx.textAlign = "center";
    ctx.font = "bold 42px Arial";
    ctx.fillText("MSKBA", 128, 46);
    ctx.font = "bold 189px Arial";
    ctx.fillText(String(number), 128, 211);
    const tex = new T.CanvasTexture(canvas);
    tex.colorSpace = T.SRGBColorSpace;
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
        for(let i=j*16;i<(j+1)*16;i++){
          v.set(rest.getX(i),0,rest.getZ(i)).applyQuaternion(q)
            .addScaledVector(y>0?a:b,y).add(lower.position);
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
    joint(arm,fore,[
      [-.28,.031,.034,0],[-.216,.034,.038,0],[-.105,.048,.054,0],
      [-.062,.05,.053,0],[-.025,.045,.048,.18],[0,.044,.047,.5],
      [.025,.044,.046,.82],[.07,.048,.052,1],[.153,.062,.071,1],
      [.23,.063,.068,1],[.295,.077,.079,1],[.335,.076,.078,1],
      [.368,.058,.06,1],[.383,.031,.036,1],[.388,.009,.012,1],
    ]);
    const side=s<0?'right':'left';
    if(accessories.includes('elbow_'+side))oval(fore,cloth,0,0,0,.053,.074,.057);
    if(accessories.includes('knee_'+side))oval(shin,cloth,0,0,0,.078,.099,.085);
    // Round wrist socket follows the hand during flexion at release.
    oval(hand,skin,0,0,0,.034,.033,.036);
    if (accessories.includes('wristband_'+side)||(!style.attributes&&s<0))
      form(fore, white, [
        [-0.254, 0.036, 0.039],
        [-0.213, 0.038, 0.043],
      ]);
    oval(hand, skin, 0, 0, 0.044, 0.048, 0.025, 0.069);
    for (let i = -1.5; i < 2; i++)
      oval(
        hand,
        skin,
        0.023 * i,
        -0.023,
        0.119 - Math.abs(i) * 0.009,
        0.011,
        0.014,
        0.047,
      ).rotation.x = 0.56;
    oval(hand, skin, -s * 0.05, -0.012, 0.056, 0.016, 0.018, 0.048).rotation.y =
      -s * 0.51;
    return { s, thigh, shin, shoe, arm, fore, hand };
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
  function pose({
    time,
    stride = 0,
    walking = 0,
    reach = 0,
    bend = 0,
    ball,
    beat = 0,
    gather = 0,
    extend = 0,
    dip = 0,
    follow = 0,
    run = 0, shield = 0, side = -1, transfer = 0, leg = 0, drive = 0, dunk = false, contest = 0, blocking = 0,
  }) {
    const cycle = tau * stride,
      breath = Math.sin(time * 3);
    const lean=.035+.04*reach+.12*run+.06*dip+.89*bend+.016*beat+.16*transfer+.1*contest;
    const hip=.977-.115*dip-.043*reach-.405*bend-.027*walking
      -.018*walking*Math.cos(2*cycle)-.016*beat+.004*breath-.05*run
      -.105*transfer-.062*contest;
    body.position.set(
      0.024 * walking * Math.sin(cycle) + side*.026*reach,
      hip,
      -.043*reach-.168*bend,
    );
    body.rotation.set(
      lean,
      -0.17 * walking * Math.cos(cycle) - side*.06*reach,
      0,
      "YXZ",
    );
    head.rotation.x = -lean * 0.75 + 0.04 * reach + 0.28 * bend - 0.33 * gather;
    for (const { s, thigh, shin, shoe, arm, fore, hand } of limbs) {
      const step = (stride + (s < 0 ? 0.5 : 0)) % 1;
      const swing = Math.max(0, -Math.sin(step * tau));
      const offset =
        step < 0.5
          ? 0.335 - 1.34 * step
          : -0.335 * Math.cos((step - 0.5) * tau);
      // Sprint stance occupies less than half a cycle. The rear heel folds up
      // before the knee drives forward and both feet leave the floor.
      const recovery=T.MathUtils.clamp((step-.32)/.68,0,1);
      const runningZ=step<.32?.34-step*2.15:-.35*Math.cos(recovery*Math.PI);
      const lift=Math.sin(recovery*Math.PI);
      const highKnee=(s<0?1:0)*drive;
      const split=(s===leg?1:-1)*transfer;
      const foot = V(
        s*(.127+.047*reach-.041*walking+.095*transfer+.066*contest),
        .095+walking*T.MathUtils.lerp(.112*swing,lift*(.29+.126*Math.cos(recovery*Math.PI)),run)
          +.34*highKnee+.093*Math.max(0,split),
        T.MathUtils.lerp(offset,runningZ,run)*walking+s*.055*reach
          +.255*split+.23*highKnee-.16*drive*(s>0?1:0)
      );
      const base = V(s * 0.092, hip, body.position.z);
      shoe.position.copy(
        solve(thigh, shin, base, foot, V(0.21 * s, 0, 1), 0.46, 0.46),
      );
      shoe.rotation.set(walking*((1-run)*.38*swing+run*lift*.83)+.39*highKnee, 0.135 * s, 0);
      const shoulder = V(s * 0.206, 0.496, 0)
        .applyQuaternion(body.quaternion)
        .add(body.position);
      const target=shoulder.clone().add(V(
        s*(.064+.03*walking),-.584+.032*walking+.243*run,
        .059-offset*.91*walking+.152*run));
      const control=s===side?reach:0;
      if(control){
        target.lerp(V(ball.x, Math.max(ball.y+.142,.982-.085*beat-.78*bend-.45*transfer),ball.z-.066),control);
      }else{
        target.lerp(V(s*.438,hip+.314,.389),shield*reach);
        target.lerp(V(s*.36,hip+.24,.34+.21*contest),contest);
      }
      if (gather > 0) {
        const guide = s > 0;
        const grip = V(
          ball.x + s * (guide ? 0.139 : 0.055),
          ball.y - (guide ? 0.055 : 0.143),
          ball.z - 0.078,
        );
        const wrist = guide ? V(.22,1.81-.44*drive,.37) :
          V(-.065,2.071+(dunk?.035:0),.249+.035*drive);
        grip.lerp(wrist, extend);
        target.lerp(grip, gather);
      }
      if(blocking)target.lerp(V(s*.22,2.13,.25),blocking);
      hand.position.copy(
        solve(
          arm,
          fore,
          shoulder,
          target,
          V(s*.36,-.48-.48*gather,-1+1.55*gather),
          0.33,
          0.28,
        ),
      );
      hand.rotation.x =
        T.MathUtils.lerp(1.38-.9*run-.92*shield-.85*contest,.08+.26*beat,control);
      hand.rotation.x = T.MathUtils.lerp(
        hand.rotation.x,
        -0.77 + follow * (s < 0 ? 1.76 : 0.59),
        gather,
      );
      hand.rotation.y = -s * (0.14 + gather * 0.31);
    }
    for(const deform of bends)deform();
  }
  return { root, pose, head };
}
