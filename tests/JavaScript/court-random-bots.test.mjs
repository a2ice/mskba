import {test} from 'node:test';
import assert from 'node:assert/strict';
import {randomBotBuild,randomBotTone,warmupLooks} from '../../resources/themes/mskba_app/js/court-outfit.js';
for(const [gender,team,min,cut,max] of [['male',true,172,190,210],['male',false,180,190,200],['female',false,170,180,184]]){
 test(`generated ${gender} ${team?'team':'warmup'} population`,()=>{
  let seed=1234,light=0,tall=0,slim=0,stocky=0;
  const random=()=>((seed=(Math.imul(seed,1664525)+1013904223)>>>0)/4294967296);
  const next=warmupLooks(random),n=100000;
  for(let i=0;i<n;i++){
   const {height,body,weight}=randomBotBuild(gender,team,random);
   const tone=team?randomBotTone(random):next(gender).skin_tone;
   assert(height>=min&&height<=max&&weight>=45&&weight<=180);
   if(['light','warm','tan'].includes(tone))light++;
   if(height>=cut)tall++;
   if(body==='slim')slim++;
   if(body==='stocky')stocky++;
  }
  console.log({gender,team,light,tall,slim,stocky});
  assert(Math.abs(light/n-.8)<.01&&Math.abs(tall/n-.25)<.01&&Math.abs(slim/stocky-3)<.12);
 });
}
