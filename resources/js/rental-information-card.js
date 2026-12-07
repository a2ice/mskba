const outcomes = {available:'Время свободно',booked:'Время занято',unknown:'Требуется уточнение'};

export function renderRentalInformationCard(card, doc = document, origin = window.location.origin) {
    if (!card || !Object.hasOwn(outcomes,card.outcome) || !card.original || !Array.isArray(card.alternatives)) return null;
    const element = (tag,text,cls) => {const node=doc.createElement(tag);if(cls)node.className=cls;if(text!=null)node.textContent=String(text);return node;};
    const root=element('section',null,'app-rental-invoice-card rental-information-card');
    root.dataset.rentalInformationCard='';
    const safeHref=value=>{
        if(typeof value!=='string'||!value.startsWith('/')||value.startsWith('//'))return null;
        try{const url=new URL(value,origin);return url.origin===origin&&url.protocol.match(/^https?:$/)&&!url.username&&!url.password?url.href:null;}catch{return null;}
    };
    const appendOption=(parent,row,original)=>{
        parent.append(element('p',(!original&&row.court_name?row.court_name+' · ':'')+(row.interval||'')));
        if(row.price!=null)parent.append(element('p',(original?'Стоимость на момент уточнения: ':'')+row.price));
        const href=safeHref(row.action_url);
        if(href){const link=element('a',row.action_label||'Арендовать',original?'button primary':'button secondary');link.href=href;parent.append(link);}
    };
    root.append(element('strong',outcomes[card.outcome]),element('p',[card.venue_name,card.court_name].filter(Boolean).join(' · ')));
    appendOption(root,card.original,true);
    if(card.alternatives.length){
        root.append(element('strong','Другие варианты'));
        for(const row of card.alternatives.slice(0,3)){const option=element('div',null,'rental-information-card__alternative');appendOption(option,row,false);root.append(option);}
    }
    root.append(element('small','Уточнено '+card.observed_at+'. Время не зарезервировано. Условия проверяются повторно.'));
    return root;
}
