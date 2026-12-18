export const calmDuration=level=>10+(Math.min(10,Math.max(1,level))-1)*20/9;
export function scoreAggression(own,rival,game){
    if(game!=='streetball'&&game!=='basketball')return 0;
    return Math.floor(Math.max(0,rival-own)/((rival<5?4:rival<9?2:1)*(game==='basketball'?2:1)));
}
export function createAggression(){
    let base=3,score=0,extra=0,remaining=0,extreme=false;
    const floor=()=>Math.min(10,base+score);
    const level=()=>Math.min(extreme?11:10,floor()+extra);
    return {
        get level(){return level();},get remaining(){return remaining;},
        configure(value,bonus=0){base=Math.max(1,Math.min(10,Math.round(value)||3));score=Math.max(0,bonus);extra=Math.min(extra,(extreme?11:10)-floor());if(!extra)extreme=false;},
        hit(fall){const before=level();if(fall&&before>=10)extreme=true;
            extra=Math.min((extreme?11:10)-floor(),extra+1);
            remaining=remaining>0?remaining+10:calmDuration(before);
            return level();
        },
        tick(dt){if(extra<=0){remaining=Math.max(0,remaining-Math.max(0,dt));return;}remaining-=Math.max(0,dt);while(remaining<=0&&extra>0){extra--;extreme=false;if(extra>0)remaining+=calmDuration(level());else remaining=0;}},
        reset(){extra=score=remaining=0;extreme=false;}
    };
}
