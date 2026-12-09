@php
    $appTheme = app(\App\Presentation\Theming\ThemeResolver::class)->active() === 'mskba_app';
    $button = $appTheme ? 'button primary' : 'btn btn--primary';
@endphp
<section class="container app-account-section__inner" style="padding-block:24px">
    <a href="{{ route('account.venue-bookings.index') }}">← Мои бронирования</a>
    <h1>Распределение внешних заявок</h1>
    <p>Передача заявки заменяет участников со стороны MSKBA. Доступ получают только выбранный сотрудник с действующими полномочиями и заявитель. Причина фиксируется в аудите.</p>
    @if(session('status'))<p role="status">{{ session('status') }}</p>@endif
    @if($errors->any())<p role="alert">{{ $errors->first() }}</p>@endif
    <div style="display:grid;gap:12px">
        @forelse($rows as $row)
            <article class="panel card" style="padding:16px">
                <h2>{{ $row['venue'] }} · {{ $row['court'] }}</h2>
                <p>{{ \Carbon\CarbonImmutable::parse($row['starts_at'])->setTimezone(config('app.timezone'))->format('d.m.Y H:i') }}</p>
                <p>Действующих сотрудников: {{ $row['active_count'] }} из {{ $row['assigned_count'] }}</p>
                <form method="POST" action="{{ route('account.external-rental-claims.handover', $row['id']) }}" style="display:grid;gap:8px">
                    @csrf
                    <input type="hidden" name="version" value="{{ $row['version'] }}">
                    <label class="field-group">Ответственный сотрудник<span class="select-control"><select name="moderator_id" required>
                        <option value="">Выберите сотрудника</option>
                        @foreach($row['staff'] as $staff)
                            <option value="{{ $staff['id'] }}">{{ $staff['label'] }}{{ $staff['current'] ? ' (текущий)' : '' }}</option>
                        @endforeach
                    </select></span></label>
                    <label class="field-group">Причина передачи (без персональных данных)<textarea name="reason" minlength="10" maxlength="500" required></textarea></label>
                    <button class="{{ $button }}" type="submit" @disabled(empty($row['staff']))>Передать заявку</button>
                </form>
            </article>
        @empty
            <p>Нет заявок для распределения.</p>
        @endforelse
    </div>
    {{ $pagination->links() }}
</section>
