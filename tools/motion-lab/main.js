import * as T from 'three';
import {OrbitControls} from 'three/addons/controls/OrbitControls.js';
import {createAthlete} from '../../resources/themes/mskba_app/js/court-athlete.js';
import {finishStride} from '../../resources/themes/mskba_app/js/court-gameplay-06a.mjs';
import {FIRST_CONTACT,RIGHT_PUSH,SECOND_CONTACT} from '../../resources/themes/mskba_app/js/court-two-step.js';

const $=id=>document.getElementById(id);
const V=(...xyz)=>new T.Vector3(...xyz);
const scene=new T.Scene(),camera=new T.OrthographicCamera(-3,3,2,-2,.1,60);
const renderer=new T.WebGLRenderer({canvas:document.querySelector('canvas'),antialias:true});
renderer.setPixelRatio(Math.min(1.6,devicePixelRatio));
scene.background=new T.Color(0x152233);
const controls=new OrbitControls(camera,renderer.domElement);
controls.maxPolarAngle=Math.PI*.5;controls.minZoom=.65;controls.maxZoom=3;
controls.enablePan=false;
function view(x,z){
 camera.position.set(x,3,z);camera.zoom=1;camera.updateProjectionMatrix();
 controls.target.set(0,1.71,0);controls.update();
}
view(9,0);
$('side').onclick=()=>view(9,0);$('front').onclick=()=>view(0,9);$('back').onclick=()=>view(0,-9);
new ResizeObserver(()=>{
 const w=$('stage').clientWidth,h=$('stage').clientHeight,a=w/h,y=Math.max(2.23,3.2/a);
 Object.assign(camera,{left:-a*y,right:a*y,top:y,bottom:-y});
 camera.updateProjectionMatrix();renderer.setSize(w,h,false);draw();
}).observe($('stage'));
scene.add(new T.HemisphereLight(0xfffaff,0xaec4da,2.1));
const sun=new T.DirectionalLight(0xfff3d9,2.2);sun.position.set(4,7,3);scene.add(sun);
function solid(shape,color,x,y,z){
 const m=new T.Mesh(shape,new T.MeshStandardMaterial({color}));
 m.position.set(x,y,z);scene.add(m);return m;
}
solid(new T.BoxGeometry(10,.06,10),0x293d53,0,-.035,0);
scene.add(new T.GridHelper(10,20,0x8097ad,0x425971));
const rim=solid(new T.TorusGeometry(.23,.014,10,52),0xff6327,0,3.05,2.25);
rim.rotation.x=Math.PI/2;
const board=solid(new T.BoxGeometry(1.8,1.05,.05),0x99c3e3,0,3.43,2.65);
Object.assign(board.material,{transparent:true,opacity:.32,depthWrite:false});
solid(new T.BoxGeometry(.13,.04,.20),0xe56533,0,3.05,2.55);
const ball=solid(new T.SphereGeometry(.12,32,20),0xf77624,0,1,0);
for(const [x,y] of [[0,0],[Math.PI/2,0],[0,Math.PI/2]]){
 const seam=new T.Mesh(new T.TorusGeometry(.12,.003,5,40),new T.MeshBasicMaterial({color:0x301f1b}));
 seam.rotation.set(x,y,0);ball.add(seam);
}
const actor=createAthlete(scene,7,0x58acf5),look={skin_tone:'warm',uniform_kit:'mskba_light',shoes:'orange'};
const travel=3.65,origin=V(0,0,-2.25),axis=V(0,0,1);
let stride,apex,land,end,now=0,playing=true,release,joints;
function line(color,overlay=false){
 const l=new T.Line(new T.BufferGeometry(),new T.LineBasicMaterial({color,depthTest:!overlay}));
 l.renderOrder=overlay?10:1;scene.add(l);return l;
}
const pelvis=line(0x83ebc7),flight=line(0xff9f58),skeleton=[line(0xffdd71,true),line(0x74ffed,true)];
function pose(t){
 actor.drop();actor.feet.copy(origin);actor.orient(axis);
 actor.startShot(1,false,3.05,-1,$('style').value,1,V(-.18,1.1,-1.85),{...stride,travel,distance:4.5,jump:+$('jump').value});
 actor.feet.z+=travel*actor.advance(Math.min(t,apex));
 actor.tick(Math.min(t,apex));
 if(t>apex){
  actor.feet.z+=travel*actor.layupDescent(t-apex);actor.tick(t-apex);
 }
 actor.render(0,false,false,t<=apex,t,true);
 if(t<=apex)actor.carry(ball.position,false,t);
 else{
  const dt=t-apex,duration=.48;
  ball.position.lerpVectors(release,rim.position,dt/duration);
  ball.position.y+=4.905*dt*(duration-dt);
 }
 ball.rotation.x=t*3;
}
function reset(){
 const height=+$('height').value,jump=+$('jump').value,speed=+$('speed').value;
 $('h').value=height+' см';$('j').value=jump+' см';$('v').value=speed+' м/с';
 actor.configure({height:height/185,width:height/185,jump},look);
 stride=finishStride(travel,speed);
 apex=stride.takeoff+Math.sqrt(2*jump/981);land=2*apex-stride.takeoff;end=land+.15;
 $('seek').max=Math.round(end*1000);
 pose(apex);release=ball.position.clone();
 joints=['right','left'].map(side=>['shoe','shin','thigh','arm','fore','hand'].map(name=>scene.getObjectByName(name==='hand'?'player-hand-'+side:side+'-'+name)));
 const hips=[],balls=[];
 for(let i=0;i<=60;i++){
  pose(end*i/60);
  hips.push(joints[0][2].getWorldPosition(V()).lerp(joints[1][2].getWorldPosition(V()),.5));
  balls.push(ball.position.clone());
 }
 pelvis.geometry.setFromPoints(hips);flight.geometry.setFromPoints(balls);
 now=Math.min(now,end);draw();
}
function draw(){
 if(!joints)return;
 pose(now);
 pelvis.visible=flight.visible=$('paths').checked;
 skeleton.forEach((l,i)=>{
  l.visible=$('bones').checked;
  if(l.visible){l.geometry.setFromPoints(joints[i].map(node=>node.getWorldPosition(V())));l.frustumCulled=false;}
 });
 const t=now/stride.takeoff;
 $('badge').textContent=t<FIRST_CONTACT?'Перелёт на правую':t<RIGHT_PUSH?'Правая · опора':t<SECOND_CONTACT?'Перенос на левую':t<1?'Левая · толчок':now<apex?'Взлёт · правое колено вверх':now<land?'Выпуск и снижение':'Приземление';
 $('seek').value=Math.round(now*1000);$('time').value=now.toFixed(2)+' с';
 renderer.render(scene,camera);
}
function play(flag){playing=flag;$('play').textContent=flag?'Пауза':'Пуск';}
$('play').onclick=()=>play(!playing);
function seek(t){play(false);now=Math.min(end,Math.max(0,t));draw();}
$('seek').oninput=e=>seek(e.target.value/1000);
$('prev').onclick=()=>seek(now-1/60);$('next').onclick=()=>seek(now+1/60);
for(const id of ['speed','height','jump','style'])$(id).onchange=reset;
for(const id of ['bones','paths'])$(id).onchange=draw;
controls.addEventListener('change',()=>renderer.render(scene,camera));
let stamp=0;
reset();
renderer.setAnimationLoop(ms=>{
 if(playing){now=(now+Math.min(.05,(ms-stamp)/1000)*parseFloat($('rate').value))%end;draw();}
 stamp=ms;
});
