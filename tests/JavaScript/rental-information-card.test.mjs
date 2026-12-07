import test from 'node:test';
import assert from 'node:assert/strict';
import {renderRentalInformationCard} from '../../resources/js/rental-information-card.js';
class Element {
    constructor(tag){this.tagName=tag;this.children=[];this.dataset={};this.textContent='';}
    append(...nodes){this.children.push(...nodes);}
}
const doc={createElement:tag=>new Element(tag)},origin='https://dev.mskba.ru';
const flatten=node=>[node,...node.children.flatMap(flatten)];
const fixture=()=>({outcome:'booked',venue_name:'<img onerror=alert(1)>',court_name:'Зал',observed_at:'07.12.2026 10:00',
    original:{interval:'18:00–20:00',price:null,action_url:null},
    alternatives:[{interval:'20:00–22:00',price:'1000 RUB',action_url:'/account/venue-pre-requests/p/information/m/0',action_label:'Арендовать'}]});
test('information card renders historical result and alternative as text and safe action',()=>{
    const nodes=flatten(renderRentalInformationCard(fixture(),doc,origin));
    assert(nodes.some(node=>node.textContent==='Время занято'));
    assert(nodes.some(node=>node.textContent==='<img onerror=alert(1)> · Зал'));
    assert(nodes.some(node=>node.textContent==='1000 RUB'));
    const links=nodes.filter(node=>node.tagName==='a');
    assert.equal(links.length,1);
    assert.equal(links[0].href,origin+'/account/venue-pre-requests/p/information/m/0');
});
test('information card rejects foreign and ambiguous URLs, hides unavailable actions',()=>{
    for(const url of ['//evil.example','/\\evil.example','https://evil.example/','javascript:alert(1)',null]){
        const card=fixture();card.alternatives[0].action_url=url;
        assert.equal(flatten(renderRentalInformationCard(card,doc,origin)).filter(node=>node.tagName==='a').length,0);
    }
    assert.equal(renderRentalInformationCard({outcome:'invalid'},doc,origin),null);
});
