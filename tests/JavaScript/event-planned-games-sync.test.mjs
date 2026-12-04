import test from 'node:test';
import assert from 'node:assert/strict';
import {createPlannedGamesSync} from '../../resources/js/event-planned-games-sync.js';

test('create, update and delete refresh only the authoritative list, without navigation',async()=>{
    const calls=[],states=[],lists=[];
    const sync=createPlannedGamesSync({
        mutate:async(url,method,value)=>{calls.push([url,method,value]);return {game_id:7};},
        load:async()=>({rows:[calls.length]}),
        replace:list=>lists.push(list),
        state:state=>states.push(state),
    });
    for(const [method,value] of [['POST',{title:'Game'}],['PUT',{title:'Edited'}],['DELETE',undefined]]){
        assert.equal((await sync.perform('/games',method,value,'OK')).game_id,7);
        assert.equal(sync.blocked(),false);
    }
    assert.deepEqual(calls.map(x=>x[1]),['POST','PUT','DELETE']);
    assert.deepEqual(lists.map(x=>x.rows),[[1],[2],[3]]);
    assert.equal(states.at(-1).message,'OK');
    assert.equal(states.at(-1).busy,false);
});
test('successful mutation with failed refresh is not repeated and stale controls are blocked',async()=>{
    let mutations=0,loads=0,rendered=null,latest;
    const sync=createPlannedGamesSync({
        mutate:async()=>{mutations++;return {game_id:9};},
        load:async()=>{if(++loads===1)throw Error('offline');return ['new row'];},
        replace:value=>{rendered=value;},
        state:value=>{latest=value;},
    });
    assert.equal((await sync.perform('/games','POST',{},'OK')).game_id,9);
    assert.equal(sync.blocked(),true);assert.equal(latest.stale,true);assert.equal(latest.busy,false);
    await assert.rejects(sync.perform('/games','POST',{},'OK'),/обновите список/);
    await sync.refresh();
    assert.equal(mutations,1);assert.equal(loads,2);assert.deepEqual(rendered,['new row']);assert.equal(sync.blocked(),false);
});
test('failed mutation leaves original list and allows correction; pending request prevents parallel writes',async()=>{
    let release,loads=0,mutations=0,latest;
    const sync=createPlannedGamesSync({
        mutate:()=>{mutations++;return new Promise((resolve,reject)=>{release=reject;});},
        load:async()=>{loads++;},
        replace:()=>assert.fail('Must not replace list on a failed mutation'),
        state:value=>{latest=value;},
    });
    const first=sync.perform('/games','PUT',{},'OK');
    assert.equal(sync.blocked(),true);
    await assert.rejects(sync.perform('/games','DELETE',undefined,'OK'),/обновите список/);
    release(Error('validation'));
    await assert.rejects(first,/validation/);
    assert.equal(mutations,1);assert.equal(loads,0);assert.equal(sync.blocked(),false);assert.equal(latest.stale,false);
});
