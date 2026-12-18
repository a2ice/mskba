import test from 'node:test';
import assert from 'node:assert/strict';
import {layoutWallOpenings,freeWallCenter,lockerBenchLayout} from '../../resources/themes/mskba_app/js/court-wall-layout.js';

test('three rooms on either end wall remain visible with independent colors and no overlaps',()=>{
    const source=['locker_men','locker_women','toilet'].map((type,i)=>({type,width:1.2,height:2.1,position:50,doorColor:['#aa0000','#00aa00','#0000aa'][i]}));
    for(const sign of [-1,1]){
        const openings=layoutWallOpenings(source,9,7.5,sign);
        assert.equal(openings.length,3);
        for(let i=0;i<3;i++){
            const o=openings[i],mid=(o.left+o.right)/2;
            assert.equal(o.doorColor,source[i].doorColor);
            assert.ok(Math.abs(o.right-o.left-1.2)<1e-8);
            assert.ok(o.left>=-4.4-1e-8&&o.right<=4.4+1e-8);
            if(i){const p=openings[i-1];assert.ok(o.left-p.right>=.12-1e-8);
                assert.ok(mid-o.roomWidth/2>=(p.left+p.right)/2+p.roomWidth/2-1e-8);}
        }
    }
});

test('wall fixtures retain the selected elevation while avoiding doors and each other',()=>{
    const obstacles=[{left:-.6,right:.6,bottom:0,top:2.1}];
    assert.equal(freeWallCenter(10,2,3,1,0,obstacles),0);
    const x=freeWallCenter(10,2,1,1,0,obstacles);
    assert.ok(Math.abs(x)>=1.625-1e-8);
    assert.equal(freeWallCenter(3,3,1,1,0,obstacles),null);
});

test('locker furniture clears the full inward swing including handle at both wall orientations',()=>{
    for(const sign of [-1,1])for(const width of [.8,1.2,1.5,2.4,3]){
        const [o]=layoutWallOpenings([{type:'locker_men',width,height:2.1,position:50,hasDoor:true}],12,7,sign);
        const b=lockerBenchLayout(o);
        assert.equal(o.roomDepth,b.depth);
        assert.ok(b.start>=o.right-o.left+.199);
        assert.ok(b.center+b.length/2<=o.roomDepth-.71);
        for(let degrees=0;degrees<=90;degrees++){
            const angle=degrees*Math.PI/180;
            const doorDepth=(o.right-o.left)*Math.sin(angle)+.16;
            assert.ok(doorDepth<b.start);
        }
    }
    const [without]=layoutWallOpenings([{type:'locker_shared',width:1.2,position:50,hasDoor:false}],12,7,1);
    assert.equal(without.roomDepth,3.15);
});
