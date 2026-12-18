import {setMaxListeners} from 'node:events';
import {test} from 'node:test';
import assert from 'node:assert/strict';
import {Vector3} from 'three';
import {createCourtView} from '../../resources/themes/mskba_app/js/court-view.js';
import {createSimulationClock} from '../../resources/themes/mskba_app/js/court-performance.js';

class Element extends EventTarget {
    children=[];style={};dataset={};classList={add(){},toggle(){}};
    addEventListener(type,handler,options){
        // The entire view shares one abort signal across all control buttons.
        if(options?.signal)setMaxListeners(160,options.signal);
        super.addEventListener(type,handler,options);
    }
    append(...items){this.children.push(...items)}
    get options(){return this.children}
    insertBefore(){} setAttribute(k,v){this[k]=v} remove(){} focus(){} closest(){return null}
    getBoundingClientRect(){return {left:0,top:0,width:800,height:450}}
    setPointerCapture(){} hasPointerCapture(){return false}
    find(label){return this['aria-label']===label?this:this.children.map(c=>c.find(label)).find(Boolean)}
    emit(type,data){this.dispatchEvent(Object.assign(new Event(type,{cancelable:true}),data))}
}
globalThis.window=new Element();window.ontouchstart=null;
globalThis.document=Object.assign(new Element(),{createElement:()=>new Element()});
globalThis.location=new URL('https://dev.mskba.ru/venues/27/courts/14/3d');
function fixture(){
    const stage=new Element(),canvas=new Element(),clock=createSimulationClock(),steps=[];
    const view=createCourtView({stage,root:new Element(),orbit:{domElement:canvas},request(){}},()=>{},()=>[],()=>{});
    view.assign({heading:0,feet:new Vector3(),energy:100,eyes(){},stop(){},steer(motion){steps.push(motion)}});
    const frame=ms=>{view.tick(ms/1000,false,false,null,false,true);clock.advance(ms,slice=>view.stepInput(slice/1000));return steps.at(-1)};
    return {view,canvas,frame,forward:stage.find('Вперёд'),steps};
}
test('holding forward survives independent camera swipes, capture loss and slow frames',()=>{
    const {view,canvas,frame,forward,steps}=fixture();
    const finger={pointerType:'touch',pointerId:7,button:0},touch={changedTouches:[{identifier:31}]};
    try{
        forward.emit('pointerdown',finger);forward.emit('touchstart',touch);
        assert.equal(frame(34).z,1);
        for(let i=0;i<6;i++){
            const look={pointerType:'touch',pointerId:10+i,button:0,clientX:240,clientY:100};
            canvas.emit('pointerdown',look);
            canvas.emit('pointermove',{...look,clientX:170});
            if(i===1)forward.emit('lostpointercapture',finger);
            if(i===2)forward.emit('pointercancel',finger);
            canvas.emit('pointerup',{...look,clientX:170});
            canvas.emit('touchend',{changedTouches:[{identifier:40+i}]});
            assert(frame(i%2?100:34).length()>.99,'forward lost during swipe '+i);
        }
        assert(steps.every(v=>v.length()>.99));assert(steps.at(-1).z<0);
        const extra={changedTouches:[{identifier:32}]};
        forward.emit('touchstart',extra);
        forward.emit('touchend',touch);assert(frame(34).length()>.99);
        forward.emit('touchend',extra);assert.equal(frame(34).length(),0);
        forward.emit('touchstart',touch);assert(frame(34).length()>.99);
        forward.emit('touchcancel',touch);assert.equal(frame(34).length(),0);
        forward.emit('touchstart',touch);window.emit('blur',{});assert.equal(frame(34).length(),0);
    }finally{view.dispose()}
});
test('keyboard and pointer-only controls release independently of camera rotation',()=>{
    delete window.ontouchstart;
    const {view,canvas,frame,forward}=fixture();
    try{
        const finger={pointerType:'touch',pointerId:2,button:0};
        forward.emit('pointerdown',finger);assert.equal(frame(34).z,1);
        forward.emit('pointerup',finger);assert.equal(frame(34).length(),0);
        window.emit('keydown',{code:'KeyW'});
        canvas.emit('pointermove',{pointerType:'mouse',buttons:0,movementX:150,movementY:0});
        assert(frame(100).x<-.5);
        window.emit('keyup',{code:'KeyW'});assert.equal(frame(34).length(),0);
    }finally{view.dispose();window.ontouchstart=null}
});

test('desktop shots and passes charge independently, cancel cleanly and preserve orbit and step-back',()=>{
    const stage=new Element(),canvas=new Element(),calls=[];
    const player={heading:0,feet:new Vector3(),height:1.85,lift:0,energy:100,carrying:true,
        eyes(){},stop(){},gather(){},basket(){return {center:new Vector3(0,3.05,6)}}};
    const view=createCourtView({stage,root:new Element(),orbit:{domElement:canvas},request(){}},
        (...args)=>{if(args[0]!=='drive-start')calls.push(args)},()=>[],()=>{});
    const mouse={pointerType:'mouse',pointerId:1,button:0,clientX:400,clientY:225};
    let now=0;
    const saved=globalThis.performance;
    globalThis.performance={now:()=>now};
    try{
        view.assign(player);
        canvas.emit('pointerdown',mouse);
        canvas.emit('pointermove',{...mouse,clientX:470});
        now+=625;assert.equal(calls.length,0);
        canvas.emit('pointerup',{...mouse,clientX:470});
        assert.equal(calls[0][0],'shot');assert.equal(calls[0][4],.5);
        assert(Math.abs(calls[0][1].x)>.01);
        window.emit('keydown',{code:'Space'});now+=500;
        window.emit('keydown',{code:'Space',repeat:true});now+=500;
        assert.equal(calls.length,1);
        window.emit('keyup',{code:'Space'});
        assert.equal(calls[1][0],'pass');assert.equal(calls[1][4],.8);
        for(const reason of ['pointercancel','lostpointercapture','blur','Escape']){
            canvas.emit('pointerdown',mouse);
            if(reason==='blur')window.emit('blur',{});
            else if(reason==='Escape')window.emit('keydown',{code:'Escape'});
            else canvas.emit(reason,mouse);
            canvas.emit('pointerup',mouse);
        }
        canvas.emit('pointerdown',{...mouse,button:2});
        canvas.emit('pointermove',{...mouse,button:-1,clientX:590});
        canvas.emit('pointerup',{...mouse,button:2,clientX:590});
        assert.equal(calls.length,2);
        window.emit('keydown',{code:'Space'});canvas.emit('pointerdown',mouse);
        window.emit('keyup',{code:'Space'});canvas.emit('pointerup',mouse);
        assert.equal(calls[2][0],'stepBack');assert.equal(calls.length,3);
        canvas.emit('pointerdown',mouse);canvas.emit('pointerup',mouse);
        assert.equal(calls[3][0],'shot');
        player.carrying=false;
        window.emit('keydown',{code:'Space'});now+=250;window.emit('keyup',{code:'Space'});
        assert.equal(calls[4][0],'push');assert.equal(calls[4][4],.2);
    }finally{globalThis.performance=saved;view.dispose()}
});
