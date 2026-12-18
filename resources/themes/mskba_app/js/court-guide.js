import {pickGuide} from './court-guest.js';

export function createGuide(options, getPlayer, actors, aim) {
    let finish, guide, mode='', elapsed=0, destination, waypoint;
    const root=options.root;
    function reset(){
        if(guide)guide.guard(null);
        if(guide?.statistician)root.dispatchEvent(new CustomEvent('court:guide-reset'));
        guide=null;
        mode='';
        elapsed=0;
        waypoint=null;
    }
    function select(){
        const bots=actors.filter(p=>p!==getPlayer()&&p.ai);
        const detail={bots,guide:null};
        root.dispatchEvent(new CustomEvent('court:guide',{detail}));
        guide=detail.guide??pickGuide(bots);
        guide?.cancelSeat?.();
        options.request();
    }
    function face(p, other){
        if(!other)return;
        const d=other.feet.clone().sub(p.feet).setY(0);
        if(d.lengthSq()>.001)p.visitFace(d.normalize());
    }
    function leave(fast=false){
        const detail={point:getPlayer()?.visitDoor(),fast};
        root.dispatchEvent(new CustomEvent('court:destination',{detail}));
        destination=detail.point;
        finish=detail.exit??options.finishExit;
        mode=fast?'transit':'escort';
        elapsed=0;
        options.request();
    }
    function update(dt){
        const p=getPlayer();
        if(!mode||!p)return false;
        elapsed+=dt;
        if(mode==='chase'){
            guide?.guard(p.feet,p.feet,4.7);
            return true;
        }
        if(mode==='offer'){
            p.stop();
            face(p,guide);
            if(guide){
                guide.guard(null);
                guide.stop();
                face(guide,p);
                aim(p.heading);
            }
            return true;
        }
        const fast=mode==='transit';
        if(!destination || elapsed>22 || p.feet.distanceTo(destination)<.65){
            reset();
            p.stop();
            finish();
            return false;
        }
        if(guide && guide.feet.distanceTo(destination)>.95 && elapsed<16){
            guide.guard(destination,destination,1.9);
            waypoint=guide.feet;
        }else waypoint=destination;
        const dir=waypoint.clone().sub(p.feet).setY(0);
        if(waypoint!==destination && dir.length()<1.15)p.stop();
        else p.steer(dir.normalize(),dir,dt,!fast);
        aim(Math.atan2(dir.x,dir.z));
        return true;
    }
    return {
        reset, update, leave,
        doorReached(){if(mode!=='escort' && mode!=='transit')return false;reset();finish();return true;},
        get locked(){return !!mode && mode!=='chase';},
        chase(){select();mode='chase';},
        caught(){return !!guide && !!getPlayer() && guide.feet.distanceTo(getPlayer().feet)<1.25;},
        freeze(){
            if(!guide)select();
            mode='offer';
            getPlayer()?.cancelSeat();
            getPlayer()?.stop();
            if(!guide)return null;
            return {name:guide.name??options.botName(guide.id)??options.players?.[guide.id-1]?.name,statistician:guide.statistician};
        },
        transit(){
            const detail={skip:false};
            root.dispatchEvent(new CustomEvent('court:transit',{detail}));
            if(detail.skip)leave(true);
            return detail.skip;
        },
    };
}
