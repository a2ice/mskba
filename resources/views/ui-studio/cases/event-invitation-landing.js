(() => {
 const root=document.querySelector('.eil'); if(!root)return;
 const q=s=>root.querySelector(s), qa=s=>[...root.querySelectorAll(s)];
 const band=q('[data-eil-band]'), hero=q('.eil-hero'), header=q('.eil-header');
 const state=root.dataset.state, form=q('.eil-composer'), field=form.querySelector('textarea');
 let accepted=false, count=state==='full'?10:1, toastTimer, canInvite=state!=='restricted';
 const mobile=matchMedia('(max-width:599px)');
 const toast=text=>{const el=q('.eil-toast');el.textContent=text;el.hidden=false;clearTimeout(toastTimer);toastTimer=setTimeout(()=>el.hidden=true,2800)};
 const updateSticky=()=>{const offset=mobile.matches?0:parseFloat(getComputedStyle(band).marginTop)||0;const top=hero.getBoundingClientRect().bottom+offset;band.classList.toggle('is-stuck',top<=header.getBoundingClientRect().bottom+1)};
 let scheduled=false;const onScroll=()=>{if(scheduled)return;scheduled=true;requestAnimationFrame(()=>{scheduled=false;updateSticky()})};
 addEventListener('scroll',onScroll,{passive:true});addEventListener('resize',onScroll);updateSticky();
 function renderCount(){qa('[data-eil-count]').forEach(x=>x.textContent=count);q('[data-eil-capacity]').textContent=count>=10?'Свободных мест нет':'Осталось '+(10-count)+' мест';q('.eil-more').disabled=!canInvite||!accepted||count>=10;qa('[data-friend-offer]').forEach(x=>x.hidden=!canInvite||count>=10)}
 function closeDialogs(){qa('dialog[open]').forEach(x=>x.close())}
 function show(name){closeDialogs();const dialog=q('[data-dialog="'+name+'"]');dialog.showModal()}
 function press(action){qa('.eil-actions button').forEach(x=>x.setAttribute('aria-pressed',String(x.dataset.action===action)))}
 function accept(){if(!accepted&&count>=10){toast('Свободных мест нет');return}if(!accepted){accepted=true;count++}press('accept');renderCount();show('accept')}
 root.addEventListener('click',e=>{const close=e.target.closest('[data-close]');if(close){close.closest('dialog').close();return}const el=e.target.closest('[data-action]');if(!el)return;
 switch(el.dataset.action){case'accept':accept();break;case'maybe':press('maybe');toast('Ответ «Подумаю» сохранён в демо');break;case'decline':show('decline');break;case'question':q('#eil-discussion').scrollIntoView({behavior:matchMedia('(prefers-reduced-motion:reduce)').matches?'instant':'smooth',block:'start'});field.focus({preventScroll:true});break;case'friend':if(accepted&&canInvite&&count<10)show('friend');break}
 });
 qa('dialog').forEach(d=>d.addEventListener('click',e=>{if(e.target===d){const r=d.getBoundingClientRect();if(e.clientX<r.left||e.clientX>r.right||e.clientY<r.top||e.clientY>r.bottom)d.close()}}));
 q('[data-decline-form]').addEventListener('submit',e=>{e.preventDefault();if(accepted){accepted=false;count--}press('decline');renderCount();closeDialogs();toast('Приглашение отклонено (демо)')});
 field.addEventListener('input',()=>q('[data-eil-remaining]').textContent=200-field.value.length);
 field.addEventListener('keydown',e=>{if(e.key==='Enter'&&(e.ctrlKey||e.metaKey)){e.preventDefault();form.requestSubmit()}});
 form.addEventListener('submit',e=>{e.preventDefault();const text=field.value.trim();if(!text)return;const article=document.createElement('article');article.innerHTML='<i class="eil-avatar"></i><div><header><b>Вы</b><time>Только что</time></header><p></p></div>';article.querySelector('p').textContent=text;q('.eil-messages').append(article);field.value='';field.dispatchEvent(new Event('input'));toast('Сообщение добавлено в демо')});
 q('.eil-options').addEventListener('click',()=>{toast('Демонстрационный редактор сообщения')});
 function footer(){qa('.eil-footer details').forEach(x=>x.open=!mobile.matches)}footer();mobile.addEventListener('change',footer);
 renderCount();if(state==='accepted')accept();if(state==='declined')show('decline');if(state==='restricted')accept();if(state==='sticky')requestAnimationFrame(()=>q('#eil-discussion').scrollIntoView({block:'start'}));
})();