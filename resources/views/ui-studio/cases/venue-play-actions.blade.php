{{-- UI Studio only. Local navigation; no product requests or writes. --}}
@include('components.event-discussion-styles')
@include('components.venue-play-actions-styles')
@php
    $hasEvents = ($state ?? 'normal') !== 'empty';
    $rentalEnabled = ($state ?? 'normal') !== 'no-rental';
@endphp
<main class="container" style="padding-block:24px">
    <button type="button" class="button primary" data-studio-open>Хочу здесь играть</button>
</main>
<dialog class="mskba-modal venue-play-dialog venue-play-dialog--app" data-studio-play aria-labelledby="studio-play-title">
    <header class="mskba-modal__header venue-play-dialog__header">
        <h2 id="studio-play-title">Хочу здесь играть</h2>
        <button type="button" class="icon-button venue-play-dialog__close" data-studio-close aria-label="Закрыть"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M18 6l-12 12M6 6l12 12"/></svg></button>
    </header>
    <div class="mskba-modal__body venue-play-dialog__body mskba-scroll" data-step="choice">
        @include('components.venue-play-actions')
    </div>
    <div class="mskba-modal__body venue-play-dialog__body mskba-scroll" data-step="events" hidden>
        <div class="venue-play-dialog__events venue-play-candidate-events mskba-scroll">
            @foreach(['Воскресная игра на Кампусе','Вечерняя тренировка','Открытая игра','Тренировка по броскам'] as $index => $eventName)
                <button type="button" class="venue-play-dialog__event" data-studio-event="{{ $index }}">
                    <strong>{{ $eventName }}</strong>
                    <span class="venue-play-dialog__event-meta">{{ 13 + $index }} дек. · 13:00 · Игра</span>
                    <small>{{ $index + 1 }} пойдут · Подробнее</small>
                </button>
            @endforeach
        </div>
        <button type="button" class="button primary" data-venue-play-action="create">Создать мероприятие</button>
    </div>
    <div class="mskba-modal__body venue-play-dialog__body mskba-scroll" data-step="event" hidden><strong data-studio-event-title></strong><p class="muted">Демонстрационное мероприятие. Штатный экран обсуждения подключается при интеграции.</p></div>
    <div class="mskba-modal__body venue-play-dialog__body mskba-scroll" data-step="rental" hidden><p>Следующий этап — штатный выбор даты и времени аренды.</p></div>
    <div class="mskba-modal__body venue-play-dialog__body mskba-scroll" data-step="create" hidden><p>Следующий этап — штатная форма создания мероприятия с выбранной площадкой.</p></div>
    <div class="mskba-modal__body venue-play-dialog__body mskba-scroll" data-step="favorite" hidden><p>Информационный попап избранного остаётся без изменений.</p></div>
    <footer class="mskba-modal__footer venue-play-dialog__footer" data-studio-footer hidden>
        <button type="button" class="button secondary" data-studio-back>Назад</button>
    </footer>
</dialog>
<script type="module">
const dialog=document.querySelector('[data-studio-play]');
const title=dialog.querySelector('h2');
const footer=dialog.querySelector('[data-studio-footer]');
const labels={choice:'Хочу здесь играть',events:'Мероприятия на площадке',event:'Мероприятие',rental:'Арендовать площадку',create:'Создать мероприятие',favorite:'Добавить в избранное'};
let history=['choice'];
const render=()=>{
    const step=history.at(-1);
    title.textContent=labels[step];
    dialog.querySelectorAll('[data-step]').forEach(pane=>{pane.hidden=pane.dataset.step!==step;});
    footer.hidden=step==='choice'||step==='favorite';
    (dialog.querySelector('[data-step="'+step+'"] button') || dialog.querySelector('[data-studio-close]')).focus({preventScroll:true});
};
document.querySelector('[data-studio-open]').addEventListener('click',()=>{history=['choice'];dialog.showModal();render();});
dialog.addEventListener('click',event=>{
    const action=event.target.closest('[data-venue-play-action]');
    const card=event.target.closest('[data-studio-event]');
    if(action){history.push(action.dataset.venuePlayAction);render();}
    else if(card){dialog.querySelector('[data-studio-event-title]').textContent=card.querySelector('strong').textContent;history.push('event');render();}
    else if(event.target.closest('[data-studio-back]')){if(history.length>1)history.pop();render();}
    else if(event.target.closest('[data-studio-close]'))dialog.close();
});
dialog.showModal();render();
</script>
