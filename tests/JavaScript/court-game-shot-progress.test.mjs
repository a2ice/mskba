import test from 'node:test';
import assert from 'node:assert/strict';
import {applyShotProgress} from '../../resources/themes/mskba_app/js/court-game-shot-progress.js';
import {attemptProfile,shotProfile,pointsForShot} from '../../resources/themes/mskba_app/js/court-game-rules.js';

test('shot progress follows the exact fixed steps and keeps each skill independent',()=>{
    const initial={three:5,mid:5,freeThrow:5,speed:null};
    const made={kind:'three',made:true,cap:950};
    const miss={...made,made:false};
    const next=applyShotProgress(initial,[made]);
    assert.deepEqual(next,{...initial,three:5.1});
    assert.deepEqual(applyShotProgress(next,Array(10).fill(miss)),initial);
    assert.deepEqual(applyShotProgress(initial,[{...made,cap:700},{...miss,cap:700}]),{...initial,three:5.129});
    assert.equal(applyShotProgress({three:9.99},[made]).three,10);
    assert.equal(applyShotProgress({three:.001},[miss]).three,0);
});

test('an off-target throw is classified by its direction, not the closest basket',()=>{
    const rings=[{center:{x:-12.425,y:3.05,z:0},scoring:{inside:1,freeThrowX:-8.2,keyHalfWidth:2.45,threePointRadius:6.6,zoneBoundary:3}},
        {center:{x:12.425,y:3.05,z:0},scoring:{inside:-1,freeThrowX:8.2,keyHalfWidth:2.45,threePointRadius:6.6,zoneBoundary:3}}];
    const shot=attemptProfile({x:4,y:1,z:0},{x:-3,y:1,z:0},rings,28);
    assert.equal(shot.key,'three');assert.equal(shot.maximum,.70);
    assert.equal(attemptProfile({x:-8.2,y:1,z:0},{x:-3,y:1,z:0},rings,28).key,'mid');
});

test('both free-throw stripes use live two-point scoring and mid-range progress',()=>{
    for(const side of [-1,1]){
        const ring={x:side*12.425,z:0};
        const scoring={inside:-side,freeThrowX:side*8.2,keyHalfWidth:2.45,threePointRadius:6.6};
        const initial={freeThrow:9,mid:5,three:2};
        for(const z of [-2.4,0,2.4]){
            const from={x:scoring.freeThrowX,z};
            const shot=shotProfile(from,ring,scoring,28,initial);
            assert.equal(pointsForShot(from,ring.x,scoring),2);
            assert.equal(shot.key,'mid');
            assert.ok(Math.abs(shot.probability-shot.maximum*.5)<1e-12);
            const next=applyShotProgress(initial,[{kind:shot.key,cap:Math.round(shot.maximum*1000),made:true}]);
            assert.ok(next.mid>5);assert.equal(next.freeThrow,9);
        }
        assert.equal(pointsForShot({x:side*5,z:0},ring.x,scoring),3);
    }
});

test('release quality scales the relevant skill without changing the progression cap',()=>{
    const scoring={inside:-1,freeThrowX:8.2,keyHalfWidth:2.45,threePointRadius:6.6};
    const skills={freeThrow:8,mid:5,three:3};
    for(const [x,key] of [[8.2,'mid'],[10,'mid'],[2,'three']]){
        const profile=quality=>shotProfile({x,z:0},{x:12.425,z:0},scoring,28,skills,quality);
        const base=profile();
        assert.equal(base.key,key);
        assert.equal(profile(1).probability,base.maximum*skills[key]/10);
        assert.equal(profile(.25).probability,base.probability/4);
        assert.equal(profile(.25).maximum,base.maximum);
    }
});

test('a side basket uses its own centre rather than the primary court axis for progress',()=>{
    const ring={x:7,y:3.05,z:6};
    const scoring={inside:-1,sideHoop:true,ringZ:6,threePointRadius:6.75};
    assert.equal(shotProfile({x:7,z:2},ring,scoring,28,{mid:5,three:5}).key,'mid');
    assert.equal(shotProfile({x:-2,z:6},ring,scoring,28,{mid:5,three:5}).key,'three');
});
