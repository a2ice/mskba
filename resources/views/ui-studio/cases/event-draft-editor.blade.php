{{-- Isolated UI candidate; no product requests or persistence. --}}
@include('components.event-draft-panel-styles')
@include('components.event-quick-create-styles')
<main class="container event-draft-page" style="padding-block:32px">
    <h2>Черновик мероприятия</h2>
    <div class="event-draft-notice" data-draft-notice data-state="info" role="status"><p data-draft-notice-text>Это черновик. Заполните необходимые данные, чтобы опубликовать мероприятие.</p><ul data-draft-notice-errors hidden></ul></div>
    <form data-draft-editor novalidate class="event-draft-panels" data-app-draft style="margin-block:20px">
        @include('components.event-draft-section-nav')
        <x-event-draft-panel key="base" title="Основное" summary="Игра" :open="true">
            <div class="field-group"><label for="draft-title">Название</label><input id="draft-title" name="title" required maxlength="150" value="Игра"></div>
            <div class="field-group"><label for="draft-type">Тип мероприятия</label><span class="select-control"><select id="draft-type" name="type" required><option>Игра</option><option>Турнир</option></select><svg aria-hidden="true" viewBox="0 0 24 24"><use href="#chevron-down"/></svg></span></div>
            <div class="field-group"><label for="draft-description">Описание</label><textarea id="draft-description" name="description" maxlength="5000" rows="3"></textarea></div>
        </x-event-draft-panel>
        <x-event-draft-panel key="schedule" title="Место и время" summary="Не указано">
            <div class="field-group"><label for="draft-venue">Площадка</label><input id="draft-venue" name="venue" placeholder="Выберите площадку" data-publish-required></div>
            @include('components.event-draft-schedule-fields',['draftStart'=>$state==='multiple'?'2026-12-01T19:00':''])
            <div class="field-group"><button type="button" class="quick-event-dialog__venue-map-link" data-studio-preview>Посмотреть расписание и цены</button><p class="muted" role="status" data-studio-preview-note hidden>Демо: на рабочей странице открывается общий календарь выбранной площадки.</p></div>
            @include('components.event-time-comment-fields')
        </x-event-draft-panel>
        <x-event-draft-panel key="participants" title="Участники" summary="Без ограничения">
            <div class="field-group"><label for="draft-capacity">Максимальное число участников</label><input id="draft-capacity" name="max_participants" type="number" min="2" max="500" placeholder="Без ограничения"></div>
            <label class="check-label"><input type="checkbox" name="organizer_participates" checked><span>Я участвую в мероприятии</span></label>
        </x-event-draft-panel>
        <x-event-draft-panel key="pricing" title="Стоимость" summary="Бесплатное мероприятие">
            @include('components.event-participation-pricing-fields',['draftPricing'=>true])
        </x-event-draft-panel>
        <x-event-draft-panel key="settings" title="Настройки" summary="Публичное мероприятие">
            <div class="field-group"><label for="draft-visibility">Видимость</label><span class="select-control"><select id="draft-visibility" name="visibility"><option>Публичное</option><option>По приглашению</option></select><svg aria-hidden="true" viewBox="0 0 24 24"><use href="#chevron-down"/></svg></span></div>
            @include('components.event-feedback-fields')
        </x-event-draft-panel>
        <footer class="panel event-draft-panels__footer" data-draft-footer data-app-keyboard-hide>
            <p class="error" data-draft-global-error role="alert" hidden></p><p class="muted" data-studio-result role="status" hidden></p>
            <div class="event-draft-footer-actions"><button type="button" class="button primary" data-draft-publish>Опубликовать</button></div>
        </footer>
    </form>
    <p class="muted">Конец контейнера редактора. Действия ниже не закрепляются вместе с ним.</p>
</main>
<script type="module">
{!! file_get_contents(resource_path('js/components/section-scrollspy.js')) !!}
{!! preg_replace('/^import[^\n]*\n/m', '', file_get_contents(resource_path('js/event-draft-panels.js'))) !!}
const root=document.querySelector('[data-draft-editor]');
root.addEventListener('submit',event=>event.preventDefault());
const field=name=>root.elements.namedItem(name);
mountEventDraftPanels(root,{
    async saveSection(panel){
        const key=panel.dataset.draftPanel;
        const summaries={base:()=>field('title').value,schedule:()=>[field('venue').value,field('starts_at').value.replace('T',' ')].filter(Boolean).join(' · ')||'Не указано',participants:()=>field('max_participants').value||'Без ограничения',pricing:()=>field('is_paid').value==='1'?'Платное мероприятие':'Бесплатное мероприятие',settings:()=>field('visibility').value};
        return {summary:summaries[key]()};
    },
    async publish(){const result=root.querySelector('[data-studio-result]');result.hidden=false;result.textContent='Проверка пройдена (демо, публикации нет).';}
});
root.querySelector('[data-studio-preview]').addEventListener('click',()=>{root.querySelector('[data-studio-preview-note]').hidden=false;});
const state=@json($state);
const panels=[...root.querySelectorAll('[data-draft-panel]')];
if(state==='multiple')panels[1].open=panels[3].open=true;
if(state==='saved'){panels[0].querySelector('[data-draft-apply]').click();}
if(state==='error')root.querySelector('[data-draft-publish]').click();
if(state==='paid'){panels[3].open=true;root.querySelector('[data-event-paid]').click();}
</script>
