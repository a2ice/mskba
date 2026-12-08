<div class="account-contracts-workspace" data-context-result-total="{{ $contracts->total() }}">
    <form class="account-contracts-workspace__filters" method="GET" action="{{ route('account.contracts') }}" data-unified-contract-filters aria-label="Фильтры контрактов">
        <label>Тип контракта
            <span class="select-control">
                <select name="type">
                    <option value="">Все типы</option>
                    @foreach($contractTypes as $type)
                        <option value="{{ $type->value }}" @selected(($filters['type'] ?? '') === $type->value)>{{ $type->value === 'event' ? 'Мероприятие' : $type->label() }}</option>
                    @endforeach
                </select>
                @include('account.partials.native-select-chevron')
            </span>
        </label>
        <label>Статус контракта
            <span class="select-control">
                <select name="status">
                    <option value="">Все статусы</option>
                    @foreach($unifiedStatuses as $value => $status)
                        @php($unavailable = $status['venue_only'] && (!empty($filters['type']) && $filters['type'] !== 'venue' || !collect($contractTypes)->contains(fn ($type) => $type->value === 'venue')))
                        <option value="{{ $value }}" data-venue-only="{{ $status['venue_only'] ? '1' : '0' }}" @selected(($filters['status'] ?? '') === $value) @disabled($unavailable) @if($unavailable) hidden @endif>{{ $status['label'] }}</option>
                    @endforeach
                </select>
                @include('account.partials.native-select-chevron')
            </span>
        </label>
        <button type="submit" class="account-contracts-workspace__primary">Найти</button>
        <a class="account-contracts-workspace__reset" href="{{ route('account.contracts') }}"><svg aria-hidden="true"><use href="#refresh"/></svg> Сбросить</a>
    </form>
    @if(session('status'))<p role="status">{{ session('status') }}</p>@endif
    @include('account.partials.agent-agreements')
    <p class="account-contracts-workspace__count" role="status">Найдено: {{ $contracts->total() }}</p>
    <div class="account-contracts-workspace__cards">
        @forelse($contracts as $record)
            @php($typeLabel = $record['type']->value === 'event' ? 'Мероприятие' : $record['type']->label())
            <article class="account-contracts-workspace__card">
                <div class="account-contracts-workspace__card-head">
                    <div>
                        <p class="account-contracts-workspace__eyebrow">{{ $typeLabel }}</p>
                        <h2><a href="{{ $record['details_url'] }}">{{ $record['title'] }}</a></h2>
                    </div>
                    <span class="account-contracts-workspace__status is-{{ $record['status']['tone'] }}">{{ $record['status']['label'] }}</span>
                </div>
                <p>Роль: <strong>{{ $record['role'] ?? '—' }}</strong></p>
                @if($record['pending_revision'] ?? null)
                    <p><a href="{{ $record['details_url'] }}">Редакция {{ $record['pending_revision'] }} ожидает вашего ответа</a></p>
                @endif
                @if($record['is_contract'])
                    <div class="account-contracts-workspace__meta">
                        <span>№ {{ $record['number'] }}</span>
                        <span>С {{ $record['starts'] ?? 'даты назначения' }}{{ $record['expires'] ? ' по '.$record['expires'] : ' · бессрочно' }}</span>
                    </div>
                @endif
                @if(filled($record['comment']))<p>{{ $record['comment'] }}</p>@endif
                <div class="account-contracts-workspace__actions">
                    <a class="account-contracts-workspace__secondary" href="{{ $record['details_url'] }}">Подробнее</a>
                    @if($record['entity_url'])
                        <a class="account-contracts-workspace__secondary" href="{{ $record['entity_url'] }}">{{ match($record['type']->value) { 'venue' => 'Посмотреть площадку', 'venue_court' => 'Посмотреть зал', 'event' => 'Посмотреть мероприятие', 'team' => 'Посмотреть команду', 'league' => 'Посмотреть лигу', 'company' => 'Посмотреть компанию', 'sports_section' => 'Посмотреть секцию', default => 'Посмотреть '.mb_strtolower($typeLabel) } }}</a>
                    @endif
                </div>
            </article>
        @empty
            <div class="account-contracts-workspace__empty">{{ empty($filters['type']) && empty($filters['status']) ? 'У вас ещё нет контрактов.' : 'Контрактов с такими параметрами нет.' }}</div>
        @endforelse
    </div>
    @if($contracts->hasPages())
        <div class="account-contracts-workspace__pagination">{{ $contracts->links() }}</div>
    @endif
</div>
