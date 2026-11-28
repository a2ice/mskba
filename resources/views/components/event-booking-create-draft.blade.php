@php
    $appTheme = app(\App\Presentation\Theming\ThemeResolver::class)->active() === 'mskba_app';
    $tz = $booking->venue->schedule?->timezone ?: config('app.timezone','Europe/Moscow');
@endphp
<section class="container app-account-section__inner" style="padding-block:24px">
    <a href="{{ route('account.venue-bookings.show',$booking) }}">← К аренде</a>
    <h1>Создать мероприятие</h1>
    <p>{{ $booking->venue->name }} · {{ $booking->court?->publicName() ?? 'Вся площадка' }} · {{ $booking->starts_at->setTimezone($tz)->format('d.m.Y H:i') }}–{{ $booking->ends_at->setTimezone($tz)->format('H:i') }}</p>
    <p>Статус аренды: {{ $booking->status->label() }}. Будет создан черновик мероприятия, связанный с этой арендой.</p>
    <form class="panel {{ $appTheme ? '' : 'card' }}" style="padding:16px" method="POST" action="{{ route('account.venue-bookings.event.draft.store',$booking) }}">
        @csrf
        <input type="hidden" name="event_request_id" value="{{ old('event_request_id',(string) \Illuminate\Support\Str::uuid()) }}">
        @if($errors->any())<p class="error" role="alert">{{ $errors->first() }}</p>@endif
        <div class="field-group">
            <label for="booking-draft-title">Название</label>
            <input id="booking-draft-title" class="form-control" name="title" value="{{ old('title','Игра') }}" minlength="2" maxlength="150" required>
        </div>
        <div class="field-group">
            <label for="booking-draft-type">Тип мероприятия</label>
            <span class="select-control"><select id="booking-draft-type" name="type" class="form-control" required>
                @foreach(\App\Modules\Event\Domain\Enums\EventTypeEnum::creatable() as $type)
                    <option value="{{ $type->value }}" @selected(old('type','game')===$type->value)>{{ $type->label() }}</option>
                @endforeach
            </select><svg aria-hidden="true" viewBox="0 0 24 24"><use href="#chevron-down"/></svg></span>
        </div>
        <button class="{{ $appTheme ? 'button primary' : 'btn btn--primary' }}" type="submit">Создать мероприятие</button>
    </form>
</section>
