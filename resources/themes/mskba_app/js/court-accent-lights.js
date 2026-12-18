import {PointLight} from 'three';

// Keep one flash in the max-quality shader variant instead of adding and
// removing a light for every phone, selfie and shutter.
export function courtAccentLights(scene){
    let flash=null,screen=null,laptop=null,remaining=0;
    function remove(light){if(light){light.removeFromParent();light.dispose();}}
    function configure(mode,model,play=true){
        const enabled=mode==='max';
        const next=model?.getObjectByName('court-desk-laptop')??null;
        if(laptop!==next||!enabled){remove(screen);screen=null;}
        laptop=next;
        if(enabled&&laptop&&!screen){
            screen=new PointLight(0xbdeaff,.19,1.05,2);
            screen.name='court-laptop-glow';
            screen.position.set(0,.177,-.018);
            laptop.add(screen);
        }
        if(!enabled||!play){remove(flash);flash=null;remaining=0;}
        else if(!flash){
            flash=new PointLight(0xfff6e5,0,3);
            flash.name='court-phone-flash';scene.add(flash);
        }
    }
    function shutter({position,direction}){
        if(!flash)return;
        flash.position.copy(position).addScaledVector(direction,.035);
        remaining=.105;flash.intensity=7;
    }
    function tick(seconds){
        if(!remaining)return;
        remaining=Math.max(0,remaining-seconds);
        flash.intensity=7*remaining/.105;
    }
    return {configure,shutter,tick,dispose:()=>configure(null,null,false)};
}
