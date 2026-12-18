import {test} from 'node:test';
import assert from 'node:assert/strict';
import {webcrypto} from 'node:crypto';
import {createLocalShotProgress,localAttempts,syncLocalShotProgress} from '../../resources/themes/mskba_app/js/court-local-progress.js';
if(!globalThis.crypto)globalThis.crypto=webcrypto;
function store(){
    const m=new Map();
    return {get length(){return m.size;},key:i=>[...m.keys()][i]??null,getItem:k=>m.get(k)??null,setItem:(k,v)=>m.set(k,v),removeItem:k=>m.delete(k)};
}
const initial={three:5,mid:5,freeThrow:5};
const noop=()=>{};
test('local attempts never send, update immediately and reload with same UUID',()=>{
    const s=store();let current;let calls=0;
    const fetch=globalThis.fetch;globalThis.fetch=()=>{calls++;throw Error('Network forbidden');};
    try{
        let p=createLocalShotProgress(11,7,initial,v=>current=v,noop,s);
        p.initialize();p.record({kind:'mid',cap:950,made:true});
        assert.equal(current.mid,5.1);const id=localAttempts(7,s)[0].attempt.id;
        p.dispose();p.record({kind:'mid',cap:950,made:true});
        assert.equal(localAttempts(7,s).length,1);
        p=createLocalShotProgress(12,7,initial,v=>current=v,noop,s);
        p.initialize();assert.equal(current.mid,5.1);
        assert.equal(localAttempts(7,s)[0].attempt.id,id);
        assert.equal(calls,0);
    }finally{globalThis.fetch=fetch;}
});
test('account separation and free throw canonicalization',()=>{
    const s=store();let current;
    createLocalShotProgress(1,1,initial,v=>current=v,noop,s).record({kind:'freeThrow',cap:950,made:true});
    assert.equal(current.mid,5.1);assert.equal(current.freeThrow,5);
    assert.equal(localAttempts(1,s)[0].attempt.kind,'mid');assert.equal(localAttempts(2,s).length,0);
});
test('return sync sends original UUID, only clears acknowledged attempts',async()=>{
    const s=store();
    const p=createLocalShotProgress(15,2,initial,noop,noop,s);
    p.record({kind:'three',cap:800,made:true});
    const id=localAttempts(2,s)[0].attempt.id;
    let calls=0;
    assert.equal(await syncLocalShotProgress(2,{storage:s,send:async()=>({ok:false})}),0);
    assert.equal(localAttempts(2,s).length,1);
    assert.equal(await syncLocalShotProgress(2,{storage:s,csrf:'test',send:async(url,opt)=>{
        calls++;assert.equal(url,'/court-games/15/shots');assert.equal(opt.headers['X-CSRF-TOKEN'],'test');
        assert.equal(JSON.parse(opt.body).attempts[0].id,id);
        return {ok:true,json:async()=>({skills:initial})};
    }}),1);
    assert.equal(calls,1);assert.equal(localAttempts(2,s).length,0);
    assert.equal(await syncLocalShotProgress(2,{storage:s,send:async()=>{throw Error('unexpected');}}),0);
});
test('storage failure preserves in-session skills and reports limitation',()=>{
    let current,status;
    const p=createLocalShotProgress(2,1,initial,v=>current=v,v=>status=v,null);
    p.record({kind:'mid',cap:950,made:true});
    assert.equal(current.mid,5.1);assert.match(status,/Хранилище недоступно/);
});
