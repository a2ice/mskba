import {eventTime} from './public-date.js';
// One canvas, drawn only when the scene configuration is rebuilt.
export function drawEventBanner(ctx,width,height,event,color='#18212b',hasMore=false){
 const rows=event?[event.title,event.time,event.court].filter(Boolean):['Нет актуальных мероприятий'];
 if(event&&hasMore){
  if(width>=height*3)rows.push('Есть еще и другие варианты! Подробнее - смотри на флаере!');
  else rows.push('Есть еще и другие варианты!','Подробнее - смотри на флаере!');
 }
 ctx.fillStyle=color;ctx.textAlign='center';ctx.textBaseline='middle';
 const step=height/(rows.length+1);
 for(let i=0;i<rows.length;i++){
  const weight=i===0?'bold ':'',max=width*.90;
  let size=Math.max(8,Math.floor(step*(i===0?.78:.62)));
  ctx.font=weight+size+'px system-ui, sans-serif';
  const text=String(i===1&&event?.time?eventTime(ctx,event,max):rows[i]);
  const measured=ctx.measureText(text).width;
  if(measured>max){size=Math.max(8,Math.floor(size*max/measured));ctx.font=weight+size+'px system-ui, sans-serif';}
  ctx.fillText(text,width/2,step*(i+1),max);
 }
}
