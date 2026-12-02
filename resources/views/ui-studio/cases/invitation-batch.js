// UI Studio local interaction only. No fetch, account routes, cookies, submission or storage.
(() => {
 const root=document.querySelector('[data-invitation-batch]'); if(!root)return;
 const q=s=>root.querySelector(s), qa=s=>[...root.querySelectorAll(s)], state=root.dataset.state;
 const note=q('[data-preview-note]');
 const notify=text=>{note.textContent=text+' — демонстрация, реальное действие не выполнено.';note.hidden=false;};
 const list=q('[data-batch-list]');
 if(list){
   const connections=list.dataset.connections==='1', type=q('[data-batch-type]'), status=q('[data-batch-status]'), cards=qa('[data-record]');
   let direction=state==='outgoing'?'outgoing':'incoming', mode=['loading','error'].includes(state)?state:'normal';
   const records=()=>cards.filter(c=>c.isConnected);
   const options=(select,items,key,label,all)=>{const prev=select.value, unique=new Map(items.map(c=>[c.dataset[key],c.dataset[label]]));select.replaceChildren(new Option(all,''),...[...unique].map(([value,text])=>new Option(text,value)));select.value=unique.has(prev)?prev:'';select.disabled=!unique.size;};
   const sync=()=>{
     const all=records(), scoped=all.filter(c=>connections||c.dataset.recordDirection===direction);
     options(type,all,'recordType','recordTypeLabel','Все типы');
     const byType=scoped.filter(c=>!type.value||c.dataset.recordType===type.value);
     options(status,byType,'recordStatus','recordStatusLabel','Все статусы');
     const shown=byType.filter(c=>!status.value||c.dataset.recordStatus===status.value);
     all.forEach(c=>{c.hidden=mode!=='normal'||!shown.includes(c)});
     qa('[data-direction]').forEach(b=>{const on=b.dataset.direction===direction;b.classList.toggle('is-current',on);b.setAttribute('aria-pressed',String(on))});
     q('[data-batch-count]').textContent=mode==='normal'?'Найдено: '+shown.length:'';
     const empty=q('[data-batch-empty]');empty.hidden=mode!=='normal'||shown.length>0;
     empty.textContent=all.length?'Нет записей с такими параметрами.':connections?'У вас ещё нет связей.':'У вас ещё нет приглашений.';
     q('[data-batch-loading]').hidden=mode!=='loading';q('[data-batch-error]').hidden=mode!=='error';
     list.setAttribute('aria-busy',String(mode==='loading'));
   };
   sync();
   if(state==='filtered')type.value='event';
   if(state==='personal')type.value='personal';
   if(state==='requests')status.value='pending';
   sync();
   let removing=null;
   type.addEventListener('change',()=>{status.value='';sync()});status.addEventListener('change',sync);
   root.addEventListener('click',e=>{const b=e.target.closest('button');if(!b)return;
     if(b.dataset.direction){direction=b.dataset.direction;status.value='';sync()}
     if(b.hasAttribute('data-batch-reset')){type.value='';status.value='';sync()}
     if(b.hasAttribute('data-batch-retry')){mode='normal';sync()}
     if(b.hasAttribute('data-remove-connection')){removing=b.closest('[data-record]');q('[data-remove-dialog]').showModal()}
     if(b.hasAttribute('data-remove-cancel'))q('[data-remove-dialog]').close();
     if(b.hasAttribute('data-remove-confirm')){q('[data-remove-dialog]').close();removing?.remove();removing=null;sync();q('[data-batch-type]').focus();notify('Связь удалена из тестового списка')}
   });
 }
 const create=q('[data-create-form]');
 if(create){
   const purpose=q('[data-create-purpose]'),channel=q('[data-create-channel]'),ctx=q('[data-context-select]'),error=q('[data-create-error]');
   const labels={event:'Вечерняя игра в баскетбол',team:'Баскетбольная команда',section:'Баскетбольная секция'};
   purpose.value=labels[state]?state:'personal';channel.value=['email','link','conflict'].includes(state)?(state==='link'?'link':'email'):'user';
   const sync=()=>{q('[data-create-context]').hidden=purpose.value==='personal';ctx.replaceChildren(new Option(labels[purpose.value]||''));q('[data-create-user]').hidden=channel.value!=='user';q('[data-create-email]').hidden=channel.value!=='email';q('[data-create-link]').hidden=channel.value!=='link';q('[data-create-trust]').hidden=!['personal','event'].includes(purpose.value);q('[data-create-trust]').textContent=purpose.value==='event'?'При фактическом принятии приглашения организатор и участник добавляются в доверенные списки друг друга.':'Приглашение к личной связи.';error.hidden=true};
   const result=()=>{create.hidden=true;q('[data-create-result]').hidden=false;q('[data-create-result] h2').focus()};
   purpose.addEventListener('change',sync);channel.addEventListener('change',sync);sync();
   if(state==='conflict'){error.textContent='Не удалось подтвердить возможность приглашения по этому контакту.';error.hidden=false}
   if(state==='created')result();
   q('[data-create-submit]').addEventListener('click',()=>{const email=q('#invite-email'),user=q('#invite-user');if(channel.value==='email'&&(!email.value||!email.checkValidity())||channel.value==='user'&&!user.value){error.textContent='Укажите адресата приглашения.';error.hidden=false;(channel.value==='email'?email:user).focus();return}result()});
   q('[data-create-reset]').addEventListener('click',()=>{create.hidden=false;q('[data-create-result]').hidden=true;purpose.focus();sync()});
 }
 const send=q('[data-chat-send]');
 if(send)send.addEventListener('click',()=>{const field=q('#invite-chat-text'),value=field.value.trim();if(!value){field.focus();return}const article=document.createElement('article');article.className='app-messages__bubble app-messages__bubble--outgoing';const label=document.createElement('strong');label.textContent='Вы';const p=document.createElement('p');p.className='app-messages__bubble-body';p.textContent=value;article.append(label,p);q('[data-chat-log]').append(article);field.value='';q('[data-chat-error]').hidden=true;article.scrollIntoView({block:'nearest'});field.focus();notify('Сообщение добавлено в тестовую переписку')});
 const panels=qa('[data-context-panel]');
 if(panels.length){
   let intent='accept';
   const show=next=>{if(next==='normal')intent='accept';panels.forEach(p=>p.hidden=p.dataset.contextPanel!==next);panels.find(p=>!p.hidden)?.querySelector('h2')?.focus();note.hidden=true;};
   root.addEventListener('click',e=>{const b=e.target.closest('[data-context-next]');if(!b)return;const panel=b.closest('[data-context-panel]');if(panel.dataset.contextPanel==='new'){for(const input of panel.querySelectorAll('input[required]'))if(!input.reportValidity())return}if(b.dataset.contextIntent)intent=b.dataset.contextIntent;const next=b.dataset.contextNext;show(root.dataset.kind==='invitation-admin-context'&&next==='pending'&&intent==='decline'?'declined':next)});
 }
 root.addEventListener('click',e=>{const b=e.target.closest('[data-preview-label]');if(b)notify(b.dataset.previewLabel)});
})();
