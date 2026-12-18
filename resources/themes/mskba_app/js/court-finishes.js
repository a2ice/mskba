// Input is in centimetres. All geometry and ballistics below use metres.
export const jumpCm=value=>Math.min(200,Math.max(30,Math.round(Number(value)||85)));
export const armRatio=.275;
export const reach=height=>Math.round(height*100)/100*(1+armRatio);
export const clearance=.18;
export function ability(height,jump,rim){
    const margin=Math.round((reach(height)+jumpCm(jump)/100-rim)*1e6);
    return [100000,150000,200000,250000].filter(t=>margin>=t).length;
}
// Generated adult male guests can execute every dunk tier on a standard rim.
export function guestJump(heightCm,gender,random=Math.random){
    if(gender!=='male')return Math.round(65+random()*15);
    const minimum=Math.ceil((3.30-reach(heightCm/100))*100)+2;
    return jumpCm(Math.max(minimum,90)+Math.floor(random()*8));
}
export function dunkLiftFor(rim,height){
    // At the minimum reach the centre of the ball is 8 cm above the wrist.
    return Math.max(.12,rim+.10-reach(height));
}
export const alleyRelease=(rim,height)=>.16+Math.sqrt(2*dunkLiftFor(rim,height)/9.81);
export function dunkPlan(tier,distance,hand,random=Math.random){
    if(!tier||distance<1-1e-8||distance>3+1e-8)return null;
    const hop=distance<=2+1e-8;
    if(hop&&tier<2)return null;
    const style=hop?'hop':'two-step';
    const options=[{style,hand}];
    if(!hop&&tier>=3)options.push({style,hand:0},{style,hand,turn:90},{style,hand:0,hang:true});
    if(tier===4){
        if(hop)options.push({style,hand:0},{style,hand:0,hang:true});
        options.push({style,hand:0,turn:90},{style,hand,turn:180});
    }
    const choice=options[Math.floor(random()*options.length)];
    return {...choice,turn:(choice.turn||0)*hand,hang:choice.hang?.5+1.5*random():0};
}
// The input chooses a finish, while reach still gates dunk eligibility.
export function runningFinishPower(tier,strength,hand){
    const power=Math.min(1,Math.max(0,Number(strength)||0));
    if(tier<1||power<.35)return {kind:1,power,hand};
    return {kind:2,power,hand:tier>=3&&power>=.72?0:hand,style:'two-step',turn:0,hang:0};
}
export function layupFlight(pos,drive,random=Math.random){
    const {center,scoring:{inside}}=drive.ring;
    const roll=random(),success=roll<.90,side=Math.sign(drive.ring.scoring.sideHoop?drive.from.x-center.x:drive.from.z-center.z)||1;
    const target=center.clone();
    const bank=drive.bank?{x:center.x,y:center.y,z:center.z,inside,success,missSide:side}:null;
    if(bank){
        target.x-=inside*.26;
        target.y+=.43;
        target.z+=side*.135;
    }else if(!success)target[drive.ring.scoring.sideHoop?'x':'z']+=side*.54;
    const delta=target.sub(pos);
    const time=Math.max(bank?.55:.49,Math.sqrt(2*(Math.max(0,delta.y)+Math.hypot(delta.x,delta.z)*(bank?1.08:2.1))/9.81));
    delta.y+=4.905*time*time;
    return {velocity:delta.divideScalar(time),bank,roll,success};
}
