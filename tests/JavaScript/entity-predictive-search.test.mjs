import test from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {runInNewContext} from 'node:vm';
const source=readFileSync(new URL('../../resources/themes/mskba_dark/js/features/entity-predictive-search.js',import.meta.url),'utf8').replace('export function','function');
function fixture(){
    let doc;
    class Node{
        constructor(){this.listeners={};this.dataset={};this.value='';this.children=[];this.hidden=false;this.attrs={};
            const classes=new Set();this.classList={add:x=>classes.add(x),remove:x=>classes.delete(x),contains:x=>classes.has(x),toggle(x,on){on?classes.add(x):classes.delete(x);}};}
        addEventListener(type,fn){this.listeners[type]=fn;}
        dispatchEvent(event){this.listeners[event.type]?.(event);}
        setAttribute(k,v){this.attrs[k]=v;}
        removeAttribute(k){delete this.attrs[k];}
        append(...nodes){this.children.push(...nodes);}
        replaceChildren(...nodes){this.children=nodes;}
        querySelectorAll(){return this.children;}
        focus(){doc.activeElement=this;}
        click(){this.listeners.click?.({});}
    }
    const root=new Node(),input=new Node(),value=new Node(),results=new Node(),clear=new Node(),message=new Node(),submit=new Node(),chip=new Node(),label=new Node(),remove=new Node(),form=new Node(),dialog=new Node();
    results.classList.add('d-none');
    results.id='results';
    const selectors={'[data-entity-predictive-input]':input,'[data-entity-predictive-value]':value,'[data-entity-predictive-results]':results,'[data-entity-predictive-clear]':clear,'[data-entity-predictive-message]':message,'[data-entity-predictive-chip]':chip};
    root.querySelector=k=>selectors[k]??null;
    root.closest=k=>k==='form'?form:k==='dialog'?dialog:null;
    form.querySelector=()=>submit;
    chip.querySelector=k=>k==='button'?remove:label;
    root.dataset={minimumLength:'2',searchUrl:'/candidates',searchParam:'query',resultsKey:'users'};
    doc={addEventListener(){},createElement(){return new Node();},activeElement:input};
    const timers=new Map(),requests=[];let serial=0;
    runInNewContext(source+'\ninitEntityPredictiveSearch(root);',{root,document:doc,HTMLElement:Node,HTMLInputElement:Node,Event,URL,AbortController,
        window:{location:{origin:'https://mskba.test'},setTimeout(fn){timers.set(++serial,fn);return serial;},clearTimeout(id){timers.delete(id);}},
        fetch:(url,opts)=>new Promise(resolve=>requests.push({url,signal:opts.signal,respond:users=>resolve({ok:true,json:async()=>({users})})}))});
    return {root,input,value,results,clear,submit,chip,label,remove,doc,requests,
        type(text){input.value=text;input.dispatchEvent({type:'input'});},
        flush(){const entries=[...timers.values()];timers.clear();return Promise.all(entries.map(fn=>fn()));}};
}
test('predictive invitation picker cancels stale requests, requires a selected ID and supports keyboard selection and chip clear',async()=>{
    const f=fixture();
    assert.equal(f.submit.disabled,true);
    f.type('an');const first=f.flush();
    assert.equal(f.requests[0].url.searchParams.get('query'),'an');
    f.type('anna');const second=f.flush();
    assert.equal(f.requests[0].signal.aborted,true);
    f.requests[1].respond([{id:'42',name:'Anna'}]);await second;
    f.requests[0].respond([{id:'1',name:'Old'}]);await first;
    assert.equal(f.results.children.length,1);
    assert.equal(f.results.children[0].dataset.id,'42');
    assert.equal(f.submit.disabled,true);
    f.root.listeners.keydown({key:'ArrowDown',preventDefault(){}});
    assert.equal(f.doc.activeElement,f.results.children[0]);
    f.doc.activeElement.click();
    assert.equal(f.value.value,'42');
    assert.equal(f.submit.disabled,false);
    assert.equal(f.chip.hidden,false);
    assert.equal(f.label.textContent,'Anna');
    f.remove.click();
    assert.equal(f.value.value,'');
    assert.equal(f.chip.hidden,true);
    assert.equal(f.submit.disabled,true);
});

test('already invited candidate remains visible, links to history and never selects a recipient',async()=>{
    const f=fixture();
    f.type('dio');const response=f.flush();
    f.requests[0].respond([{id:'42',name:'dio',disabled:true,meta:'Приглашение уже отправлено',href:'/events/1/invitations?page=2#sent-invitation-8'}]);
    await response;
    const option=f.results.children[0];
    assert.equal(option.href,'https://mskba.test/events/1/invitations?page=2#sent-invitation-8');
    assert.equal(option.dataset.selectionBlocked,'1');
    assert.match(option.children[1].textContent,/Перейти к приглашению/);
    option.click();
    assert.equal(f.value.value,'');
    assert.equal(f.submit.disabled,true);
});
