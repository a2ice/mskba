@props(['key', 'title', 'summary' => '', 'open' => false, 'saved' => false])
<details class="panel event-draft-panel" data-draft-panel="{{ $key }}" @if($open) open @endif>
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
            <button type="button" class="button primary" data-draft-apply>Применить</button>
        </div>
        <p class="error" role="alert" data-draft-request-error hidden></p>
    </div>
</details>
