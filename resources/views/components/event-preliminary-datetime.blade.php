@php
    $dateTimeId = $dateTimeId ?? 'draft';
    $dateTimeValue = $dateTimeValue ?? '';
    $dateTimePublishRequired = $dateTimePublishRequired ?? false;
    $dateTimeExample = \Carbon\CarbonImmutable::now($timezone ?? config('app.timezone','Europe/Moscow'))->addHour();
@endphp
<div class="field-group quick-event-dialog__field">
    <label for="{{ $dateTimeId }}-date">Предварительная дата и время @unless($dateTimePublishRequired)<small>(необязательно)</small>@endunless</label>
    <input type="hidden" name="starts_at" value="{{ $dateTimeValue }}" data-draft-start-value @if($dateTimeId==='quick') data-quick-starts-at @endif>
    <div class="event-preliminary-datetime__row">
        <div class="event-preliminary-datetime__control">
            <div class="event-preliminary-datetime__part event-preliminary-datetime__part--date">
            <input id="{{ $dateTimeId }}-date" class="form-control" type="date" aria-label="Дата" data-draft-date data-draft-error-field="starts_at" @if($dateTimePublishRequired) data-publish-required @endif value="{{ substr($dateTimeValue,0,10) }}">
            <span class="event-preliminary-datetime__placeholder" data-draft-date-placeholder aria-hidden="true" @if(substr($dateTimeValue,0,10)) hidden @endif><span data-draft-placeholder-text>{{ $dateTimeExample->format('d.m.Y') }}</span><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><rect x="4" y="6" width="16" height="15" rx="2"/><path d="M8 3v6m8-6v6M4 11h16"/></svg></span>
            </div>
            <div class="event-preliminary-datetime__part event-preliminary-datetime__part--time">
            <input id="{{ $dateTimeId }}-time" class="form-control" type="time" aria-label="Время" data-draft-time @if($dateTimePublishRequired) data-publish-required @endif value="{{ substr($dateTimeValue,11,5) }}">
            <span class="event-preliminary-datetime__placeholder" data-draft-time-placeholder aria-hidden="true" @if(substr($dateTimeValue,11,5)) hidden @endif><span data-draft-placeholder-text>{{ $dateTimeExample->format('H:i') }}</span><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><circle cx="12" cy="12" r="8"/><path d="M12 7v5l3 2"/></svg></span>
            </div>
        </div>
        @if($dateTimeQuick ?? false)<button type="button" class="button secondary" data-draft-today @if(substr($dateTimeValue,0,10)) hidden @endif>Сегодня</button>@endif
    </div>
</div>
