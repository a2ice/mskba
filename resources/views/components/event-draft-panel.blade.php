@props(['key', 'title', 'summary' => '', 'open' => false, 'saved' => false])
@php($panelApp = app(\App\Presentation\Theming\ThemeResolver::class)->active() === 'mskba_app')
<details class="panel event-draft-panel {{ $panelApp ? '' : 'card' }}" id="event-draft-{{ $key }}" data-draft-panel="{{ $key }}" @if($open) open @endif>
    <summary class="event-draft-panel__heading">
        <span class="event-draft-panel__heading-copy">
            <span class="event-draft-panel__title">{{ $title }}</span>
            <span class="muted event-draft-panel__summary" data-draft-summary>{{ $summary }}</span>
        </span>
        <span class="event-draft-panel__status" data-draft-saved @if(!$saved) hidden @endif>
            <svg aria-hidden="true" viewBox="0 0 24 24"><use href="#check"/></svg><span class="sr-only">Сохранено</span>
        </span>
        <span class="event-draft-panel__error error" data-draft-panel-error hidden>Проверьте данные</span>
        <svg class="event-draft-panel__chevron" aria-hidden="true" viewBox="0 0 24 24"><use href="#chevron-down"/></svg>
    </summary>
    <div class="event-draft-panel__body">
        {{ $slot }}
        <div class="event-draft-panel__actions">
            <p class="error" role="alert" data-draft-request-error hidden></p>
            <button type="button" class="{{ $panelApp ? 'button primary' : 'btn btn--primary' }}" data-draft-apply>Применить</button>
        </div>
    </div>
</details>
