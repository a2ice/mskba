@php
    $appTheme = app(\App\Presentation\Theming\ThemeResolver::class)->active() === 'mskba_app';
    $primary = $appTheme ? 'button primary' : 'btn btn--primary';
    $secondary = $appTheme ? 'button secondary' : 'btn btn--secondary';
    $pending = $claim->status === \App\Modules\VenueBooking\Domain\Enums\ExternalRentalClaimStatus::PENDING;
@endphp
<section class="container app-account-section__inner" style="padding-block:24px">
    <a href="{{ route('account.venue-bookings.index') }}">← Назад к бронированиям</a>
    <h1>Связать мероприятие с внешней арендой</h1>
    <p>{{ $claim->venue?->name }} · {{ $claim->court?->publicName() }} · {{ $claim->starts_at->setTimezone(config('app.timezone'))->format('d.m.Y H:i') }}–{{ $claim->ends_at->setTimezone(config('app.timezone'))->format('H:i') }}</p>
    <p><strong>{{ $claim->status->label() }}</strong></p>
    <p>{{ $pending ? 'Предварительная связь с черновиком не подтверждает аренду. После решения модератора связь станет действительной только при совпадении параметров черновика.' : 'Привязка не создаёт оплату и не публикует черновик.' }}</p>
    @if($errors->any())<p role="alert">{{ $errors->first() }}</p>@endif
    @if($hasPlan)
        <article class="panel card" style="padding:16px">
            <h2>Предварительно связанный черновик</h2>
            @if($planned)
                <a href="{{ route('events.show', $planned->routeIdentifier()) }}">{{ $planned->title }}</a>
            @else
                <p>Черновик недоступен. Вы можете снять предварительную связь.</p>
            @endif
            <form method="POST" action="{{ route('account.external-rental-claims.link.save', $claim) }}">
                @csrf
                <input type="hidden" name="version" value="{{ $claim->version }}">
                <input type="hidden" name="action" value="detach">
                <button class="{{ $secondary }}" type="submit">Снять предварительную связь</button>
            </form>
        </article>
    @endif
    <h2>Подходящие {{ $pending ? 'черновики' : 'мероприятия' }}</h2>
    <div style="display:grid;gap:12px">
        @forelse($events as $event)
            <article class="panel card" style="padding:16px">
                <h3>{{ $event->title }}</h3>
                <p>{{ $event->status->label() }}</p>
                @if($planned?->id === $event->id)
                    <p>Предварительно связано</p>
                @else
                    <form method="POST" action="{{ route('account.external-rental-claims.link.save', $claim) }}">
                        @csrf
                        <input type="hidden" name="version" value="{{ $claim->version }}">
                        <input type="hidden" name="action" value="attach">
                        <input type="hidden" name="event_id" value="{{ $event->id }}">
                        <button class="{{ $primary }}" type="submit">{{ $pending ? 'Связать предварительно' : 'Привязать' }}</button>
                    </form>
                @endif
            </article>
        @empty
            <p>Подходящих мероприятий пока нет.</p>
        @endforelse
    </div>
    {{ $events->links() }}
    @if($canCreate && !$hasPlan)
        <article class="panel card" style="padding:16px;margin-block:16px">
            <h2>Создать черновик</h2>
            <p>Площадка, зал и время будут заполнены из заявки. Остальные условия можно настроить в черновике.</p>
            <form method="POST" action="{{ route('account.external-rental-claims.link.save', $claim) }}" style="display:grid;gap:12px">
                @csrf
                <input type="hidden" name="version" value="{{ $claim->version }}">
                <input type="hidden" name="action" value="create">
                <label class="field-group">Название<input class="form-control" name="title" required minlength="2" maxlength="150" value="{{ old('title') }}"></label>
                <label class="field-group">Тип<span class="select-control"><select class="form-control" name="type" required>
                    @foreach(\App\Modules\Event\Domain\Enums\EventTypeEnum::creatable() as $type)
                        <option value="{{ $type->value }}" @selected(old('type') === $type->value)>{{ $type->label() }}</option>
                    @endforeach
                </select></span></label>
                <button class="{{ $primary }}" type="submit">Создать черновик</button>
            </form>
        </article>
    @endif
</section>
