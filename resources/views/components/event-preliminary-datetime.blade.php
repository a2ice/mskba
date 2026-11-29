@php
    $dateTimeId = $dateTimeId ?? 'draft';
    $dateTimeValue = $dateTimeValue ?? '';
    $dateTimePublishRequired = $dateTimePublishRequired ?? false;
@endphp
<div class="field-group quick-event-dialog__field">
    <label for="{{ $dateTimeId }}-date">Предварительная дата и время @unless($dateTimePublishRequired)<small>(необязательно)</small>@endunless</label>
    <input type="hidden" name="starts_at" value="{{ $dateTimeValue }}" data-draft-start-value @if($dateTimeId==='quick') data-quick-starts-at @endif>
    <div class="event-preliminary-datetime__row">
        <div class="event-preliminary-datetime__control">
            <input id="{{ $dateTimeId }}-date" class="form-control" type="date" aria-label="Дата" data-draft-date data-draft-error-field="starts_at" @if($dateTimePublishRequired) data-publish-required @endif value="{{ substr($dateTimeValue,0,10) }}">
            <input id="{{ $dateTimeId }}-time" class="form-control" type="time" aria-label="Время" data-draft-time @if($dateTimePublishRequired) data-publish-required @endif value="{{ substr($dateTimeValue,11,5) }}">
        </div>
        @if($dateTimeQuick ?? false)<button type="button" class="button secondary" data-draft-today @if(substr($dateTimeValue,0,10)) hidden @endif>Сегодня</button>@endif
    </div>
</div>
