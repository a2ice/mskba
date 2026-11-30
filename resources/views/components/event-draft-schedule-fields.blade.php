@php
    $draftStart = $draftStart ?? '';
    $draftDuration = $draftDuration ?? 90;
@endphp
<div class="event-draft-schedule-grid" data-draft-schedule-fields data-draft-timezone="{{ $timezone ?? config('app.timezone','Europe/Moscow') }}">
    @include('components.event-preliminary-datetime', ['dateTimeId'=>'draft','dateTimeValue'=>$draftStart,'dateTimeQuick'=>true,'dateTimePublishRequired'=>true])
    <div class="field-group event-draft-duration">
        <label for="draft-duration">Продолжительность</label>
        <span class="select-control"><select class="form-control" id="draft-duration" name="duration_minutes" required>
            @foreach(collect(range(30,480,30))->push($draftDuration)->unique()->sort()->values() as $minutes)
                <option value="{{ $minutes }}" @selected($minutes===$draftDuration)>{{ $minutes }} мин.</option>
            @endforeach
        </select><svg aria-hidden="true" viewBox="0 0 24 24"><use href="#chevron-down"/></svg></span>
    </div>
</div>
