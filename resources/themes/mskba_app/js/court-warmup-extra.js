const exercises=['left','right','bend','side','idle','toe-hops','torso-back','fatigue-stretch','head-roll'];
export function pickExercise(bot,last,random=Math.random,grounded=false){
 if(!grounded&&bot&&last!=='jump'&&random()<.05)return {kind:'jump',remaining:random()<.7?1:2};
 const choices=exercises.filter(k=>k!==last&&(!grounded||k!=='toe-hops'));
 return {kind:choices[Math.floor(random()*choices.length)]};
}
export const rollSeconds=3.2;
// Encode a single reversible timeline in the existing replay warmup channel.
export function headRoll(value){
 if(value<15||value>16)return null;
 const t=(value-15)*rollSeconds;
 const angle=2*Math.PI*smooth((t-.4)/(rollSeconds-.4));
 return {yaw:.56*Math.cos(angle)*smooth(t/.4),pitch:-.4*Math.sin(angle)};
}
const clamp=x=>Math.max(0,Math.min(1,x));
const smooth=x=>{x=clamp(x);return x*x*(3-2*x);};
export const HOP_PERIOD=.42;
export function warmupHop(value){
 if(value<12.2||value>=13.2)return null;
 const t=(value-12.2)*HOP_PERIOD,air=.22,launch=.10,land=launch+air;
 return {lift:t>=launch&&t<land?Math.max(0,4.905*(t-launch)*(land-t)):0,
  load:t<launch?.24*Math.sin(Math.PI*t/launch):t>=land?.20*Math.sin(Math.PI*clamp((t-land)/(HOP_PERIOD-land))):0,
  toe:t<launch?smooth(t/launch):t<land?1:1-smooth((t-land)/(HOP_PERIOD-land))};
}
export const fatigueWeight=value=>value>=13.3&&value<=14.3?clamp(value-13.3):0;
export function extraWarmupValue(kind,time,duration){
 const p=clamp(time/duration);
 if(kind==='head-roll')return 15+clamp(Math.min(time,duration-time)/rollSeconds);
 if(kind==='toe-hops')return time>=duration?0:12.2+(time%HOP_PERIOD)/HOP_PERIOD;
 if(kind==='torso-back')return 10.5+(1-p)*1.49;
 if(kind==='fatigue-stretch')return 13.3+smooth(time/.45)*smooth((duration-time)/.55);
 return 0;
}
