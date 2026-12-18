const months=['янв.','февр.','мар.','апр.','мая','июн.','июл.','авг.','сент.','окт.','нояб.','дек.'];
export function shortDate(iso){
    const match=/^(\d{4})-(\d{2})-(\d{2})$/.exec(iso);
    if(!match||!months[+match[2]-1])return iso;
    return [+match[3],months[+match[2]-1],match[1]].join('\u00a0');
}
export function eventTime(ctx,item,width){
    const labels=item.timeVariants;
    if(!Array.isArray(labels)||!labels.length)return item.time;
    return labels.find(label=>ctx.measureText(label).width<=width)??labels.at(-1);
}
