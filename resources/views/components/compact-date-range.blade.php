@php
    $rangeFromName = $fromName ?? 'date_from';
    $rangeToName = $toName ?? 'date_to';
    $rangeTitle = $rangeLabel ?? 'Период';
    $rangeRequired = $rangeRequired ?? false;
    $formatRangeDate = static fn ($value) => filled($value)
        ? str_replace('.', '', \Carbon\CarbonImmutable::parse($value)->locale('ru')->isoFormat('D MMM YYYY'))
        : null;
@endphp
<div class="mskba-date-range" data-compact-date-range role="group" aria-label="{{ $rangeTitle }}">
    <span class="mskba-date-range__title">{{ $rangeTitle }}</span>
    <div class="mskba-date-range__row">
        @foreach([['from', $rangeFromName, $from ?? '', 'Дата с', 'С'], ['to', $rangeToName, $to ?? '', 'Дата по', 'По']] as [$side, $name, $value, $accessible, $empty])
            @if($side === 'to')<span class="mskba-date-range__separator" aria-hidden="true">–</span>@endif
            <label class="mskba-date-range__endpoint">
                <span data-date-range-label aria-hidden="true">{{ $formatRangeDate($value) ?? $empty }}</span>
                <input type="date" name="{{ $name }}" value="{{ $value }}" aria-label="{{ $accessible }}" data-date-range-input="{{ $side }}" data-empty-label="{{ $empty }}" @required($rangeRequired)>
            </label>
        @endforeach
    </div>
    @error($rangeToName)<span role="alert">{{ $message }}</span>@enderror
</div>
