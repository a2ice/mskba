@extends('theme::layouts.app')

@section('content')
<section class="section app-invitation">
    <div class="container app-invitation__container">
        <p><a href="{{ route('events.attendance-invitations.index', $event->routeIdentifier()) }}">Фактические участники</a> · <a href="{{ route('events.games.show', [$event->routeIdentifier(), $game->id]) }}">К игре</a></p>
        <h1>Историческая корректировка состава</h1>
        <div class="panel app-invitation__panel">
            <h2>{{ $game->title ?: 'Игра №'.$game->id }}</h2>
            <p>{{ $event->title }} · Редакция статистики №{{ $game->statistics_version }}</p>
            <p>Подтверждённый счёт: @foreach($sides as $side) {{ $side->display_name }} — {{ $side->score }}{{ !$loop->last ? ';' : '' }} @endforeach</p>
            <p>Здесь можно добавить пропущенного игрока, который выходил на замену. Исходный счёт и стартовые составы не меняются. Добавление к мероприятию уже выполнено независимо от этой операции.</p>
            @if(session('status'))<p role="status">{{ session('status') }}</p>@endif
            @if($errors->any())<p role="alert">{{ $errors->first() }}</p>@endif
            @php($labels = [
                'minutes'=>'Минуты', 'close_made'=>'Ближние: попадания', 'close_attempted'=>'Ближние: попытки',
                'mid_made'=>'Средние: попадания', 'mid_attempted'=>'Средние: попытки',
                'three_made'=>'Дальние: попадания', 'three_attempted'=>'Дальние: попытки',
                'free_throw_made'=>'Штрафные: попадания', 'free_throw_attempted'=>'Штрафные: попытки',
                'offensive_rebounds'=>'Подборы в нападении', 'defensive_rebounds'=>'Подборы в защите',
                'assists'=>'Передачи', 'steals'=>'Перехваты', 'blocks'=>'Блок-шоты',
                'turnovers'=>'Потери', 'fouls'=>'Фолы',
            ])
            @if($sources->isNotEmpty())
                <form method="POST" action="{{ route('events.games.historical-corrections.store', [$event->routeIdentifier(), $game->id]) }}" class="app-invitation-form">
                    @csrf
                    <label>Подтверждённое индивидуальное приглашение
                        <select name="invitation_id" required>
                            <option value="">Выберите приглашение</option>
                            @foreach($sources as $source)
                                <option value="{{ $source->id }}" @selected((string)old('invitation_id') === (string)$source->id)>№{{ $source->id }} · {{ $source->accepted_at?->format('d.m.Y H:i') }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label>Сторона<select name="slot" required><option value="">Выберите сторону</option>
                        @foreach($sides as $side)<option value="{{ $side->slot }}" @selected(old('slot') === $side->slot)>{{ $side->display_name }}</option>@endforeach
                    </select></label>
                    <label>Причина корректировки<textarea name="reason" maxlength="2000" required>{{ old('reason') }}</textarea></label>
                    <label>Статистика<select name="statistics_mode" id="historical-statistics-mode">
                        <option value="unknown" @selected(old('statistics_mode', 'unknown') === 'unknown')>Неизвестна — только участие в игре</option>
                        @if($fullStatistics)<option value="known" @selected(old('statistics_mode') === 'known')>Известен полный протокол игрока</option>@endif
                    </select></label>
                    @if($fullStatistics)
                        <fieldset id="historical-statistics-fields">
                            <legend>Полный протокол (не заполняйте неизвестные значения нулями)</legend>
                            @foreach($fields as $field)
                                <label>{{ $labels[$field] }}<input type="number" min="0" max="32767" name="statistics[{{ $field }}]" value="{{ old('statistics.'.$field) }}"></label>
                            @endforeach
                        </fieldset>
                    @endif
                    <button class="button primary" type="submit">Предложить корректировку</button>
                </form>
            @else
                <p>Нет подтверждённых индивидуальных приглашений. Сначала добавьте фактического участника в мероприятие.</p>
            @endif
            <h2>История корректировок</h2>
            @forelse($history as $correction)
                <section class="panel">
                    <h3>№{{ $correction->id }} · {{ ['pending'=>'Ожидает подтверждения','applied'=>'Применена','rejected'=>'Отклонена'][$correction->status] ?? $correction->status }}</h3>
                    <p>Приглашение №{{ $correction->invitation_id }} · Сторона {{ $correction->proposal['slot'] }} · Исходная редакция №{{ $correction->base_version }}</p>
                    <p>{{ $correction->reason }}</p>
                    @if($correction->proposal['statistics'] === null)
                        <p>Статистика неизвестна.</p>
                    @else
                        <dl>@foreach($fields as $field)<dt>{{ $labels[$field] }}</dt><dd>{{ $correction->proposal['statistics'][$field] }}</dd>@endforeach</dl>
                    @endif
                    @if($correction->status === 'pending' && $canConfirm)
                        <form method="POST" action="{{ route('events.games.historical-corrections.decide', [$event->routeIdentifier(), $game->id, $correction->id]) }}">
                            @csrf
                            <button class="button primary" name="decision" value="approve" type="submit">Подтвердить новую редакцию</button>
                            <button class="button secondary" name="decision" value="reject" type="submit">Отклонить</button>
                        </form>
                    @endif
                </section>
            @empty
                <p>Корректировок пока нет.</p>
            @endforelse
            {{ $history->links() }}
        </div>
    </div>
</section>
<script>
    (() => {
        const mode = document.getElementById('historical-statistics-mode');
        const fields = document.getElementById('historical-statistics-fields');
        if (!mode || !fields) return;
        const sync = () => {
            const known = mode.value === 'known';
            fields.hidden = !known;
            fields.disabled = !known;
            fields.querySelectorAll('input').forEach(input => input.required = known);
        };
        mode.addEventListener('change', sync);
        sync();
    })();
</script>
@endsection
