const clamp=(n,a,b)=>Math.max(a,Math.min(b,n));
export const IMPACT_RULES=Object.freeze({frontCos:.5,legFraction:.43,maxForce:.95});
export function passImpact(hit,rules=IMPACT_RULES){
 if(!hit||hit.kind!=='pass'||!hit.contact||hit.caught||hit.self||hit.separating||hit.active===false)return null;
 if(![hit.force,hit.heading,hit.incoming?.x,hit.incoming?.z,hit.height,hit.localY].every(Number.isFinite)||hit.force<=0||hit.height<=0||hit.localY<0||hit.localY>hit.height)return null;
 const speed=Math.hypot(hit.incoming.x,hit.incoming.z);
 if(speed<1e-6)return null;
 const facing=-(Math.sin(hit.heading)*hit.incoming.x+Math.cos(hit.heading)*hit.incoming.z)/speed;
 const surprised=facing<rules.frontCos,force=clamp(hit.force,0,1),maximum=force>=rules.maxForce,legs=hit.localY/hit.height<=rules.legFraction,phone=!!hit.filming&&!!hit.phoneHeld;
 if(!surprised&&!phone)return null;
 const normalSpeed=Number.isFinite(hit.normalSpeed)?hit.normalSpeed:speed;
 const reaction=normalSpeed>=5&&(surprised||phone&&maximum);
 return {force:maximum?1:force,reaction,fall:reaction&&maximum&&normalSpeed>=17,fallStyle:surprised&&legs&&maximum?'buckled-legs':'existing-shove',dropPhone:phone,energy:reaction,anger:reaction};
}
