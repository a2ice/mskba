@php
    $draftStart = $draftStart ?? '';
    $draftDuration = $draftDuration ?? 90;
@endphp
<div class="event-draft-schedule-grid" data-draft-schedule-fields data-draft-timezone="{{ $timezone ?? config('app.timezone','Europe/Moscow') }}">
    <input type="hidden" name="starts_at" value="{{ $draftStart }}" data-draft-start-value>
    <div class="field-group">
        <label for="draft-date">Дата</label>
        <div class="event-draft-date-row">
            <input class="form-control" id="draft-date" type="date" data-draft-date data-draft-error-field="starts_at" data-publish-required value="{{ substr($draftStart,0,10) }}">
            <button type="button" class="button secondary" data-draft-today>Сегодня</button>
        </div>
    </div>
    <div class="field-group">
        <label for="draft-time">Время</label>
        <input class="form-control" id="draft-time" type="time" data-draft-time data-publish-required value="{{ substr($draftStart,11,5) }}">
    </div>
    <div class="field-group event-draft-duration">
        <label for="draft-duration">Продолжительность</label>
        <span class="select-control"><select class="form-control" id="draft-duration" name="duration_minutes" required>
            @foreach(collect(range(30,480,30))->push($draftDuration)->unique()->sort()->values() as $minutes)
                <option value="{{ $minutes }}" @selected($minutes===$draftDuration)>{{ $minutes }} мин.</option>
            @endforeach
        </select><svg aria-hidden="true" viewBox="0 0 24 24"><use href="#chevron-down"/></svg></span>
    </div>
</div>
