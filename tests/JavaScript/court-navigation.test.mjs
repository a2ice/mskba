import {test} from 'node:test';
import assert from 'node:assert/strict';
import {isCourtGameHash,isCourtGameActive,isDedicatedCourtGame,normalizeCourtGameUrl,courtGameReturnPath,courtViewFromHash,setCourtViewHash,exitDedicatedCourt} from '../../resources/themes/mskba_app/js/court-game-url.js';
const hall='https://dev.mskba.ru/venues/26-basketpoint-na-dubninskoy/courts/13-zal-1',game=hall+'/3d';
test('dedicated route starts without hash, hall stays a preview, legacy links remain valid',()=>{
 assert(isCourtGameActive(new URL(game)));assert(isCourtGameActive(new URL(game+'?game_id=42')));
 assert(!isCourtGameActive(new URL(hall)));assert(isCourtGameActive(new URL(hall+'#game')));
 assert(!isDedicatedCourtGame(new URL(game+'/other')));assert(!isCourtGameHash(''));
});
test('legacy camera fragments normalize once, keeping query and other history state',()=>{
 for(const [hash,mode] of [['#game',1],['#game&view=1',0],['#view=3',2]]){
  const u=new URL(game+'?game_id=42'+hash);let calls=0;
  const h={state:{other:17},replaceState(state,title,path){calls++;this.state=state;u.href=new URL(path,u).href;}};
  assert(normalizeCourtGameUrl(u,h));assert.equal(u.href,game+'?game_id=42');assert.deepEqual(h.state,{other:17,courtView:mode});
  assert(!normalizeCourtGameUrl(u,h));assert.equal(calls,1);
 }
});
test('camera selection, authentication return and refresh never append game hash',()=>{
 const originalLocation=globalThis.location,originalHistory=globalThis.history;
 try{
  globalThis.location=new URL(game+'?foo=bar');globalThis.history={state:{extra:1},replaceState(state,title,path){this.state=state;location.href=new URL(path,location).href;}};
  for(let mode=0;mode<3;mode++){setCourtViewHash(mode);assert.equal(courtViewFromHash(),mode);assert.equal(location.href,game+'?foo=bar');}
  assert.equal(courtGameReturnPath(),new URL(game).pathname+'?foo=bar');
  assert.equal(history.state.extra,1);
 }finally{if(originalLocation===undefined)delete globalThis.location;else globalThis.location=originalLocation;if(originalHistory===undefined)delete globalThis.history;else globalThis.history=originalHistory;}
});
test('direct exit hides framebuffer, shows loader, disposes scene before replacing URL',()=>{
 const calls=[],root={style:{}},title={},status={},loader={hidden:true,querySelector:s=>s.includes('title')?title:status};
 exitDedicatedCourt({root,loader,scene:{dispose(){assert.equal(root.style.visibility,'hidden');assert.equal(loader.hidden,false);calls.push('disposed');}},returnUrl:hall,leaveNative:()=>calls.push('fullscreen'),navigate:url=>{assert.equal(url,hall);calls.push('navigate');}});
 assert.deepEqual(calls,['fullscreen','disposed','navigate']);assert.equal(title.textContent,'Возвращаемся в зал');
});
test('exit is available while scene is not yet mounted',()=>{
 let called=false;exitDedicatedCourt({root:{style:{}},loader:null,scene:null,returnUrl:hall,navigate:()=>{called=true;}});assert(called);
});
