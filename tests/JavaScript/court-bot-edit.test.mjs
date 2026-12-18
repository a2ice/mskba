import {test} from 'node:test';
import assert from 'node:assert/strict';
import {botChanges,mergeBotChanges} from '../../resources/themes/mskba_app/js/court-team-roster.js';

const initial={level:3,height:195,skills:{mid:7.5,three:8}};
test('saving unchanged controls produces no update',()=>{
    assert.deepEqual(botChanges(initial,structuredClone(initial)),{});
});
test('pro to novice preserves exact stats, hidden fields and appearance',()=>{
    const old={...initial,height:195.3,memberId:22,appearance:{portrait:'/face'},skills:{mid:7.49,three:8,freeThrow:0,handling:6,defense:3,stamina:9,speed:5}};
    const changes=botChanges(initial,{...initial,level:0});
    assert.deepEqual(changes,{level:0});
    assert.deepEqual(mergeBotChanges(old,changes,7.5),{...old,level:0});
});
test('guest retains inherited pro skills when changing level',()=>{
    const result=mergeBotChanges({level:3},{level:0},7.5);
    assert.deepEqual(result.skills,{mid:7.5,three:7.5,freeThrow:7.5,handling:7.5,defense:7.5,stamina:7.5,speed:7.5});
});
test('changing one slider preserves unrounded and hidden skills',()=>{
    const changes=botChanges(initial,{...initial,skills:{mid:7.5,three:0}});
    assert.deepEqual(changes,{skills:{three:0}});
    const old={skills:{mid:7.49,three:8,freeThrow:9}};
    assert.deepEqual(mergeBotChanges(old,changes,7.5).skills,{mid:7.49,three:0,freeThrow:9});
});
