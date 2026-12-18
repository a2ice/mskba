import {test} from 'node:test';
import assert from 'node:assert/strict';
import {drawEventBanner} from '../../resources/themes/mskba_app/js/court-event-banner.js';
function canvas(){
 const calls=[];
 const ctx={font:'',measureText(text){return {width:text.length*Number(this.font.match(/(\d+)px/)?.[1]??10)*.6}},fillText(...args){calls.push(args)}};
 return {ctx,calls};
}
test('event banner shows title, time and the known hall',()=>{
 const {ctx,calls}=canvas();drawEventBanner(ctx,1024,256,{title:'Открытая тренировка',time:'20.12.2026 · 18:00–20:00',court:'Зал 2'});
 assert.deepEqual(calls.map(c=>c[0]),['Открытая тренировка','20.12.2026 · 18:00–20:00','Зал 2']);
 assert(calls.every(c=>c[1]===512&&c[2]>0&&c[2]<256&&c[3]<=1024));
});
test('unknown hall is not invented; missing event has truthful fallback',()=>{
 const {ctx,calls}=canvas();drawEventBanner(ctx,1024,256,{title:'Игра',time:'20.12.2026 · 18:00–20:00',court:null});
 assert.equal(calls.length,2);calls.length=0;drawEventBanner(ctx,1024,256,null);
 assert.deepEqual(calls.map(c=>c[0]),['Нет актуальных мероприятий']);
});
test('long title stays within texture bounds',()=>{
 const {ctx,calls}=canvas();drawEventBanner(ctx,200,600,{title:'Длинное название мероприятия '.repeat(20),time:'18:00',court:'Зал 1'});
 assert(calls.every(c=>c[3]===180));assert.equal(calls.length,3);
});
test('multiple events keep one featured event and add the flyer notice on wide and narrow banners',()=>{
 for(const [width,height] of [[1024,256],[512,640]]){
  const {ctx,calls}=canvas();
  drawEventBanner(ctx,width,height,{title:'Игра',time:'12:00',court:'Зал 1'},'#18212b',true);
  assert.equal(calls.slice(3).map(c=>c[0]).join(' '),'Есть еще и другие варианты! Подробнее - смотри на флаере!');
  assert(calls.every(c=>c[2]>0&&c[2]<height&&c[3]<=width));
  calls.length=0;drawEventBanner(ctx,width,height,null,'#18212b',true);
  assert.equal(calls.length,1);
 }
});
test('event banner chooses the longest fitting single line before shrinking the font',()=>{
 const timeVariants=['20 декабря 2026 года','20 дек. 2026','20 декабря','20 дек.'].map(s=>s+' · 12:00–14:00');
 for(const [width,index] of [[1100,0],[700,1],[640,2],[550,3]]){
  const {ctx,calls}=canvas();drawEventBanner(ctx,width,256,{title:'Игра',time:timeVariants[1],timeVariants,court:'Зал'});
  assert.equal(calls[1][0],timeVariants[index]);
 }
});
