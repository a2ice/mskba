<div class="account-contracts-workspace">
    @if(session('status'))<p role="status">{{ session('status') }}</p>@endif
    @if($errors->any())<p role="alert">{{ $errors->first() }}</p>@endif
    @if($selected)
        <p><a class="account-contracts-workspace__text-link" href="{{ route('account.invitations', ['direction' => $incoming ? 'incoming' : 'outgoing']) }}">Все приглашения</a></p>
        <article class="account-contracts-workspace__card">
            <div class="account-contracts-workspace__card-head">
                <div>
                    <p class="account-contracts-workspace__eyebrow">{{ $types[$selected->purpose] }}</p>
                    <h2>{{ $event?->title ?: 'Приглашение на мероприятие' }}</h2>
                </div>
                <span class="account-contracts-workspace__status {{ $selected->status === 'completed' ? 'is-active' : '' }}">{{ $selected->invitationStatusLabel() }}</span>
            </div>
            <p>{{ $incoming ? 'Входящее' : 'Исходящее' }} · №{{ $selected->id }}</p>
            <p>Создано: {{ $selected->created_at?->format('d.m.Y H:i') }} · Действует до {{ $selected->expires_at->format('d.m.Y H:i') }}</p>
            @if($selected->status === 'completed')
                <p>{{ $selected->isEventAttendance() ? 'Фактическое участие подтверждено.' : 'Приглашение принято. Участие было подтверждено при принятии.' }}</p>
            @elseif($incoming && $selected->canManageLink() && !$selected->isExpired())
                @if($ready)
                    <form method="POST" action="{{ route('account.invitations.respond', $selected->public_id) }}">
                        @csrf
                        @if($trustRecording)
                            <p><label><input type="checkbox" name="trust_acknowledged" value="1"> При принятии приглашения вы и организатор добавляетесь в доверенные списки друг друга, если связь не удалена и не заблокирована.</label></p>
                        @endif
                        <button class="account-contracts-workspace__primary" name="decision" value="accept" type="submit">{{ $selected->isEventAttendance() ? 'Подтвердить фактическое участие' : 'Принять' }}</button>
                        @if($selected->isEventParticipation())
                            <button class="account-contracts-workspace__secondary" name="decision" value="interested" type="submit">Подумаю</button>
                            <button class="account-contracts-workspace__secondary" name="decision" value="decline" type="submit">Отказаться</button>
                        @endif
                    </form>
                @else
                    <p>Для принятия приглашения необходимо <a href="{{ route('account.confirmation') }}">подтвердить аккаунт</a>. После подтверждения вернитесь к приглашению.</p>
                @endif
            @elseif(!$incoming && $selected->canRevokeLink())
                <form method="POST" action="{{ route('account.invitations.respond', $selected->public_id) }}">
                    @csrf
                    <button class="account-contracts-workspace__secondary" name="decision" value="revoke" type="submit">Аннулировать</button>
                </form>
            @endif
        </article>
    @else
        <nav class="account-contracts-workspace__tabs" aria-label="Направление приглашений">
            @foreach(['incoming' => 'Входящие', 'outgoing' => 'Исходящие'] as $value => $label)
                <a class="{{ $direction === $value ? 'is-current' : '' }}" @if($direction === $value) aria-current="page" @endif href="{{ route('account.invitations', ['direction' => $value]) }}">{{ $label }}</a>
            @endforeach
        </nav>
        <form class="account-contracts-workspace__filters" method="GET" action="{{ route('account.invitations') }}">
            <input type="hidden" name="direction" value="{{ $direction }}">
            <label>Контекст
                <span class="select-control"><select name="type">
                    <option value="">Все типы</option>
                    @foreach($types as $value => $label)<option value="{{ $value }}" @selected(($filters['type'] ?? '') === $value)>{{ $label }}</option>@endforeach
                </select>@include('account.partials.native-select-chevron')</span>
            </label>
            <label>Статус
                <span class="select-control"><select name="status">
                    <option value="">Все статусы</option>
                    @foreach($statuses as $status)<option value="{{ $status->value }}" @selected(($filters['status'] ?? '') === $status->value)>{{ $status->label() }}</option>@endforeach
                </select>@include('account.partials.native-select-chevron')</span>
            </label>
            <button type="submit" class="account-contracts-workspace__primary">Найти</button>
            <a class="account-contracts-workspace__reset" href="{{ route('account.invitations', ['direction' => $direction]) }}">Сбросить</a>
        </form>
        <p class="account-contracts-workspace__count" role="status">Найдено приглашений: {{ $records->total() }}</p>
        <div class="account-contracts-workspace__cards">
            @forelse($records as $record)
                <article class="account-contracts-workspace__card">
                    <div class="account-contracts-workspace__card-head">
                        <div>
                            <p class="account-contracts-workspace__eyebrow">{{ $types[$record->purpose] ?? 'Приглашение' }}</p>
                            <h2>{{ $events->get($record->scope_id)?->title ?: 'Приглашение на мероприятие' }}</h2>
                        </div>
                        <span class="account-contracts-workspace__status {{ $record->status === 'completed' ? 'is-active' : '' }}">{{ $record->invitationStatusLabel() }}</span>
                    </div>
                    <p>№{{ $record->id }} · {{ $record->created_at?->format('d.m.Y H:i') }}</p>
                    <a class="account-contracts-workspace__text-link" href="{{ route('account.invitations.show', $record->public_id) }}">Подробнее</a>
                </article>
            @empty
                <p>Приглашений пока нет.</p>
            @endforelse
        </div>
        {{ $records->links() }}
    @endif
</div>
