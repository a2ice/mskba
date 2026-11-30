@php($appTheme = app(\App\Presentation\Theming\ThemeResolver::class)->active() === 'mskba_app')
<section class="account-collection app-my-events" data-my-events data-context-result-total="{{ $events->total() }}">
    <form method="get" action="{{ route('account.my-events') }}" class="account-collection__filters" aria-label="Фильтры мероприятий" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(140px,1fr));gap:12px;align-items:end">
        <label class="field-group"><span>Тип мероприятия</span><select name="type" class="form-control">
            <option value="all" @selected($type==='all')>Все мероприятия</option>
            @foreach(\App\Modules\Event\Domain\Enums\EventTypeEnum::cases() as $kind)<option value="{{ $kind->value }}" @selected($type===$kind->value)>{{ $kind->label() }}</option>@endforeach
        </select></label>
        <label class="field-group"><span>Статус</span><select name="status" class="form-control">
            @foreach(['all'=>'Все статусы','draft'=>'Черновик','published'=>'Опубликовано'] as $key=>$label)<option value="{{ $key }}" @selected($status===$key)>{{ $label }}</option>@endforeach
        </select></label>
        <label class="field-group"><span>Дата с</span><input class="form-control" type="date" name="from" value="{{ $from }}" required></label>
        <label class="field-group"><span>Дата по</span><input class="form-control" type="date" name="to" value="{{ $to }}" required></label>
        <div style="display:flex;gap:8px;align-items:center">
            <button type="submit" class="{{ $appTheme ? 'button primary' : 'btn btn--primary' }}">Применить</button>
            <a class="{{ $appTheme ? 'button secondary' : 'btn btn--secondary' }}" href="{{ route('account.my-events') }}">Сбросить</a>
        </div>
    </form>
    <p class="account-collection__count" role="status">Найдено мероприятий: {{ $events->total() }}</p>
    <div class="account-collection__cards">
        @forelse($events as $item)
            @php($event = $item['event'])
            <article class="account-collection__card panel">
                <div class="account-collection__card-head"><span class="muted">{{ $event->type->label() }}</span><span class="account-collection__status badge">{{ $event->status->label() }}</span></div>
                <h3><a href="{{ route('events.show',$event->routeIdentifier()) }}">{{ $event->title }}</a></h3>
                <p class="muted">{{ $event->venue?->name ?? 'Площадка не указана' }} · {{ $event->starts_at?->timezone(config('app.timezone','Europe/Moscow'))->format('d.m.Y H:i') ?? $event->draft_date?->format('d.m.Y') ?? 'Дата не указана' }}</p>
                <p class="muted">{{ $item['label'] }}</p>
                <div style="display:flex;gap:8px;flex-wrap:wrap">
                    <a class="{{ $appTheme ? 'button secondary' : 'btn btn--secondary' }} account-collection__action" href="{{ route('events.show',$event->routeIdentifier()) }}">Посмотреть</a>
                    @if($item['owner'] && $event->isPreparationDraft())
                    <form method="post" action="{{ route('events.drafts.publish',$event->routeIdentifier()) }}" data-account-draft-publish data-edit-url="{{ route('events.show',$event->routeIdentifier()) }}">
                        @csrf
                        <button class="{{ $appTheme ? 'button primary' : 'btn btn--primary' }}" type="submit">Опубликовать</button>
                    </form>
                    @endif
                </div>
            </article>
        @empty
            <p class="muted">Мероприятий по выбранным условиям нет.</p>
        @endforelse
    </div>
    {{ $events->links() }}
    <p><a href="{{ route('account.events.deleted') }}">Удалённые мероприятия</a></p>
    <dialog class="mskba-modal quick-event-dialog" data-account-draft-error aria-labelledby="account-draft-error-title">
        <header class="mskba-modal__header"><h2 id="account-draft-error-title">В черновике есть ошибки</h2></header>
        <div class="mskba-modal__body"><p data-account-draft-message></p><ul data-account-draft-errors></ul></div>
        <footer class="mskba-modal__footer"><form method="dialog"><button class="{{ $appTheme ? 'button secondary' : 'btn btn--secondary' }}">Закрыть</button></form><a class="{{ $appTheme ? 'button primary' : 'btn btn--primary' }}" data-account-draft-fix hidden>Исправить</a></footer>
    </dialog>
</section>
<script>
(()=>{
    const root=document.querySelector('[data-my-events]'),dialog=root.querySelector('[data-account-draft-error]');
    const message=dialog.querySelector('[data-account-draft-message]'),list=dialog.querySelector('[data-account-draft-errors]'),fix=dialog.querySelector('[data-account-draft-fix]');
    root.querySelectorAll('[data-account-draft-publish]').forEach(form=>form.addEventListener('submit',async event=>{
        event.preventDefault();const button=form.querySelector('button');if(button.disabled)return;
        button.disabled=true;const original=button.textContent;button.textContent='Публикуем…';
        try{
            const response=await fetch(form.action,{method:'POST',credentials:'same-origin',headers:{Accept:'application/json','Content-Type':'application/json','X-Requested-With':'XMLHttpRequest','X-CSRF-TOKEN':form.querySelector('[name=_token]').value},body:JSON.stringify({sections:{}})});
            const data=await response.json().catch(()=>({}));
            if(response.ok&&data.event_url){location.assign(data.event_url);return;}
            if(response.status===422&&data.errors){
                message.textContent='Исправьте данные перед публикацией.';list.replaceChildren(...Object.values(data.errors).flat().map(text=>{const li=document.createElement('li');li.textContent=text;return li;}));
                fix.href=form.dataset.editUrl+'?check=1';fix.hidden=false;dialog.showModal();return;
            }
            throw Error('Не удалось опубликовать мероприятие. Повторите попытку.');
        }catch(error){message.textContent=error.message;list.replaceChildren();fix.hidden=true;dialog.showModal();}
        finally{button.disabled=false;button.textContent=original;}
    }));
})();
</script>
