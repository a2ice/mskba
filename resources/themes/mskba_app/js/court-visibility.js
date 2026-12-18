import {Frustum,Matrix4,Sphere,Vector3} from 'three';
import {playerDetail} from './court-graphics.js';
import {createAppearanceCache} from './court-appearance.js';
// Presentation only. Never changes the actor's logical visibility or physics.
// Use a conservative body envelope, including extended limbs, falls and jumps.
export function createCourtVisibility(){
    const staged=new Set(),frustum=new Frustum(),matrix=new Matrix4(),sphere=new Sphere(new Vector3(),1);
    const mainFrustum=new Frustum(),sleepingActors=new Set(),sleepingSpectators=new Set();
    let mainReady=false,sleepActorSteps=0,sleepSpectatorUpdates=0;
    let shown=0,skipped=0,poses=0,queries=0,photoPoses=0,photo=false,lowDetailActors=0,fullDetailActors=0,rigidSavedCalls=0;
    const appearanceCache=createAppearanceCache();
    function setCamera(camera){
        camera.updateMatrixWorld();
        matrix.multiplyMatrices(camera.projectionMatrix,camera.matrixWorldInverse);
        frustum.setFromProjectionMatrix(matrix);
    }
    function inView(actor){
        actor.bounds(sphere);
        return frustum.intersectsSphere(sphere);
    }
    return {
        beginFrame(){
            staged.clear();shown=skipped=poses=queries=photoPoses=lowDetailActors=fullDetailActors=rigidSavedCalls=0;photo=false;
            sleepingActors.clear();sleepingSpectators.clear();sleepActorSteps=sleepSpectatorUpdates=0;
        },
        outsideMainView(actor){
            if(!mainReady||actor.firstPerson())return false;
            actor.bounds(sphere);
            return !mainFrustum.intersectsSphere(sphere);
        },
        noteSleep(actor,spectator=false){
            if(spectator){sleepingSpectators.add(actor);sleepSpectatorUpdates++;}
            else{sleepingActors.add(actor);sleepActorSteps++;}
        },
        stage(actor){staged.add(actor);},
        forget(actor){staged.delete(actor);},
        notePose(query=false){poses++;if(query)queries++;if(photo)photoPoses++;},
        appearanceCache,
        dispose(){appearanceCache.clear();staged.clear();},
        present(camera,graphics=null){
            setCamera(camera);mainFrustum.copy(frustum);mainReady=true;shown=skipped=lowDetailActors=fullDetailActors=rigidSavedCalls=0;
            for(const actor of staged){
                const visible=actor.firstPerson()||inView(actor);
                if(visible)shown++;else skipped++;
                if(visible){
                    const detail=graphics?.enabled&&!actor.firstPerson()?playerDetail(camera,sphere.center,actor.headDiameter?.()??.24,graphics.height,graphics.mode,actor.detail?.()??'full'):'full';
                    actor.setDetail?.(detail);
                    if(detail==='low')lowDetailActors++;else fullDetailActors++;
                    rigidSavedCalls+=actor.mergedCalls?.()??0;
                }
                actor.present(visible);
            }
        },
        preparePhoto(camera){
            setCamera(camera);const restore=[];photo=true;
            const finish=()=>{for(let i=restore.length-1;i>=0;i--)restore[i]();};
            try{for(const actor of staged)restore.push(actor.photo(inView(actor)));return finish;}
            catch(e){finish();throw e;}finally{photo=false;}
        },
        get counts(){return {visualCandidates:staged.size,visualPresented:shown,visualSkipped:skipped,poseEvaluations:poses,poseQueryEvaluations:queries,photoPoseEvaluations:photoPoses,sleepingActors:sleepingActors.size,sleepingSpectators:sleepingSpectators.size,sleepActorSteps,sleepSpectatorUpdates,lowDetailActors,fullDetailActors,rigidSavedCalls};}
    };
}

 // Sleeping is a simulation shortcut, not a visibility flag. Keep the
 // full step for ongoing throws, requested passes and nearby contacts.
export function quietTrainingArea(feet,players,ignore=null,radius=4){
    const limit=radius*radius;
    for(const p of players){
        if(p===ignore||p.sceneVisible===false)continue;
        if(p.airborne||p.longPassPending||p.callingPass||p.preparing)return false;
        if(p.visible&&p.feet&&feet.distanceToSquared(p.feet)<=limit)return false;
        if(!p.parked&&p.ball&&feet.distanceToSquared(p.ball)<=limit)return false;
    }
    return true;
}
