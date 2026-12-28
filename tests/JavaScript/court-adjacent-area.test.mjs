import test from 'node:test';
import assert from 'node:assert/strict';
import * as THREE from 'three';
import {adjacentSettings,planAdjacentArea,createAdjacentArea} from '../../resources/themes/mskba_app/js/court-adjacent-area.js';
import {layoutWallOpenings} from '../../resources/themes/mskba_app/js/court-wall-layout.js';
import {setPortalView} from '../../resources/themes/mskba_app/js/court-room-light.js';

const aperture=(outward=1,width=1.2)=>({left:-width/2,right:width/2,height:2.1,outward,type:'exit'});
test('fresh indoor opening is simple room hidden in overview; outdoor defaults bounded',()=>{
    assert.deepEqual(adjacentSettings(null,true),{mode:'room',showOverview:false,fence:false,fenceOffset:4,fenceHeight:2.5,fencePosition:'front'});
    assert.deepEqual(adjacentSettings({mode:'outdoor'},true),{mode:'outdoor',showOverview:false,fence:true,fenceOffset:4,fenceHeight:2.5,fencePosition:'front'});
    assert.equal(planAdjacentArea(aperture(),{mode:'none'},true),null);
    const bad=adjacentSettings({mode:'street',showOverview:'0',fenceOffset:'abc',fenceHeight:99,fencePosition:'bogus'},true);
    assert.equal(bad.mode,'room');assert.equal(bad.showOverview,false);assert.equal(bad.fenceOffset,4);assert.equal(bad.fenceHeight,3);
});
test('opposite fence is parallel to each doorway at exact 4m and 2.5m',()=>{
    for(const sign of [-1,1])for(const axis of ['long','end']){
        const [o]=layoutWallOpenings([{type:'exit',width:1.4,height:2.1,position:72,adjacent:{mode:'outdoor',showOverview:true}}],15,7,sign);
        const plan=planAdjacentArea(o,o.adjacent,true);
        const f=plan.fences[0];assert.equal(f.side,'front');assert.equal(f.z1,4*sign);assert.equal(f.z2,4*sign);assert.equal(plan.fenceHeight,2.5);
        const wall=new THREE.Group(),area=createAdjacentArea(o,o.adjacent,true);
        if(axis==='end')wall.rotation.y=Math.PI/2;
        wall.position.set(7,0,9);area.position.copy(wall.position);area.rotation.copy(wall.rotation);
        wall.updateMatrixWorld();area.updateMatrixWorld();
        const mid=(o.left+o.right)/2;
        const door=wall.localToWorld(new THREE.Vector3(mid,0,0)),fence=area.localToWorld(new THREE.Vector3(mid,0,f.z1));
        assert.ok(Math.abs(door.distanceTo(fence)-4)<1e-8);
        assert.equal(area.userData.adjacentOverview,true);
        const mesh=area.getObjectByName('adjacent-fence-mesh');assert(mesh?.isLineSegments);
        assert.equal(mesh.userData.bodyWall,undefined);
        for(const post of area.children.filter(o=>o.name==='adjacent-fence-post'))assert.equal(post.geometry.parameters.height,2.5);
    }
});
test('left/right are relative to the exit, side fences retain requested offset',()=>{
    for(const sign of [-1,1]){
        const o=aperture(sign),f=planAdjacentArea(o,{mode:'outdoor',fencePosition:'left',fenceOffset:3.3,fenceHeight:2.2});
        assert.equal(f.fences[0].x1,sign*3.3);
        assert.equal(f.fences[0].x2,sign*3.3);assert.equal(f.fenceHeight,2.2);
        const g=planAdjacentArea(o,{mode:'outdoor',fencePosition:'right',fenceOffset:3.3});
        assert.equal(g.fences[0].x1,-sign*3.3);
        const u=planAdjacentArea(o,{mode:'outdoor',fencePosition:'three_sides',fenceOffset:5});
        assert.equal(u.fences.length,3);assert.equal(u.fences[0].z1,sign*5);
    }
});
test('no fence is actually no fence; simple room has no furniture and clears a wide door',()=>{
    const outdoor=createAdjacentArea(aperture(),{mode:'outdoor',fence:false});
    assert.equal(outdoor.children.some(o=>o.name.startsWith('adjacent-fence')),false);
    for(const sign of [-1,1]){
        const room=createAdjacentArea(aperture(sign,5.4),{mode:'room'});
        assert.deepEqual(room.children.map(o=>o.name).sort(),['adjacent-room-back','adjacent-room-ceiling','adjacent-room-floor','adjacent-room-side','adjacent-room-side']);
        assert.ok(room.userData.adjacentArea.depth>=5.95);
        assert.ok(room.children.every(o=>!o.castShadow&&!o.receiveShadow));
        assert.ok(room.getObjectByName('adjacent-room-back').position.z*sign>0);
    }
});
test('default overview retains hall bounds and cover; opted-in zone and open view are rendered without changing door state',()=>{
    for(const showOverview of [false,true]){
        const backdrop=createAdjacentArea(aperture(),{mode:'outdoor',showOverview});
        const portal=new THREE.Group(),cover=new THREE.Group(),leaf=new THREE.Group();
        portal.add(leaf);leaf.userData.doorLeaf={progress:.61,target:true};
        const entry={portal,cover,backdrop,showOverview};
        setPortalView(entry,false);
        assert.equal(portal.visible,true);assert.equal(backdrop.visible,showOverview);assert.equal(cover.visible,!showOverview);
        assert.equal(backdrop.getObjectByName('adjacent-street-sky').visible,false);
        setPortalView(entry,true);
        assert.equal(backdrop.visible,true);assert.equal(cover.visible,false);assert.equal(leaf.userData.doorLeaf.progress,.61);
        assert.equal(backdrop.getObjectByName('adjacent-street-sky').visible,true);
        setPortalView(entry,false);assert.equal(backdrop.visible,showOverview);
    }
    const empty={portal:new THREE.Group(),cover:new THREE.Group(),backdrop:null,keepCover:true};
    setPortalView(empty,true);assert.equal(empty.cover.visible,true);
});
test('layout preserves independent opening settings and leaves locker dimensions unchanged',()=>{
    const a=layoutWallOpenings([
        {type:'exit',width:1.2,position:20,adjacent:{mode:'outdoor',fence:false,showOverview:true}},
        {type:'passage',width:1.2,position:50,adjacent:{mode:'room'},targetCourtId:15,targetUrl:'/target'},
        {type:'storage',width:1.2,position:80}
    ],14,7,1);
    const exit=a.find(o=>o.type==='exit'),passage=a.find(o=>o.type==='passage'),room=a.find(o=>o.type==='storage');
    assert.equal(exit.adjacent.mode,'outdoor');assert.equal(exit.adjacent.fence,false);
    assert.equal(passage.targetCourtId,15);assert.equal(passage.targetUrl,'/target');
    assert.equal(room.adjacent,undefined);assert.equal(room.roomDepth,3.15);assert.ok(room.roomWidth>=1.2);
});
