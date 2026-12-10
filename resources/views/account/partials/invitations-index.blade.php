<div class="account-contracts-workspace invitation-workspace">
    <x-flash-banner />
    @if($errors->any())<p role="alert">{{ $errors->first() }}</p>@endif
    @if($selected)
        <p><a class="account-contracts-workspace__text-link" href="{{ route('account.invitations', ['direction' => $incoming ? 'incoming' : 'outgoing']) }}">Все приглашения</a></p>
        @include('account.partials.invitation-detail')
    @else
        @if($friendEnabled)
            <section class="account-contracts-workspace__card">
                <h2>Пригласить в друзья</h2>
                <form method="GET" action="{{ route('account.invitations') }}">
                    <label class="field-group">Имя или логин<input type="search" name="friend_query" value="{{ $friendQuery }}" minlength="2" maxlength="100" required></label>
                    <button class="account-contracts-workspace__secondary" type="submit">Найти</button>
                </form>
                @if(mb_strlen($friendQuery) >= 2)
                    @forelse($friendCandidates as $candidate)
                        <form method="POST" action="{{ route('account.invitations.friends.store') }}">
                            @csrf
                            <input type="hidden" name="user_id" value="{{ $candidate->id }}">
                            <span>{{ $candidate->nickname ?: $candidate->username }}</span>
                            <button class="account-contracts-workspace__primary" type="submit">Пригласить</button>
                        </form>
                    @empty
                        <p>Подходящие пользователи не найдены.</p>
                    @endforelse
                @endif
            </section>
        @endif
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
        <p class="account-contracts-workspace__count" role="status">Найдено приглашений: {{ $records->total() + $groupRecords->total() }}</p>
        <div class="account-contracts-workspace__cards">
            @forelse($records as $record)
                <article class="account-contracts-workspace__card">
                    <div class="account-contracts-workspace__card-head">
                        <div>
                            <p class="account-contracts-workspace__eyebrow">{{ $types[$record->purpose] ?? 'Приглашение' }}</p>
                            <h2>{{ $record->isExternalRentalEventLink() ? 'Привязка аренды к мероприятию' : ($record->isPersonalFriend() ? ($peerLabels->get($record->id) ?: 'Приглашение в друзья') : ($record->isSectionTrainee() ? ($sections->get($record->scope_id)?->name ?: 'Приглашение в секцию') : ($events->get($record->scope_id)?->title ?: 'Приглашение на мероприятие'))) }}</h2>
                        </div>
                        <span class="account-contracts-workspace__status {{ $record->status === 'completed' ? 'is-active' : '' }}">{{ $record->invitationStatusLabel() }}</span>
                    </div>
                    <p>№{{ $record->id }} · {{ $record->created_at?->format('d.m.Y H:i') }}</p>
                    @if(isset($invitationPeers[$record->id]))<x-invitation-peer :peer="$invitationPeers[$record->id]" :incoming="$direction === 'incoming'" />@endif
                    <a class="account-contracts-workspace__text-link" href="{{ route('account.invitations.show', $record->public_id) }}">Подробнее</a>
                </article>
            @empty
                @if($groupRecords->total() === 0)<p>Приглашений пока нет.</p>@endif
            @endforelse
        </div>
        {{ $records->links() }}
        @if($groupRecords->total() > 0)
            <h2>Приглашения в команды и секции</h2>
            <div class="account-contracts-workspace__cards">
                @foreach($groupRecords as $membership)
                    @php($expired = $membership->contract->expires_at?->isPast() ?? false)
                    <article class="account-contracts-workspace__card">
                        <div class="account-contracts-workspace__card-head">
                            <div>
                                <p class="account-contracts-workspace__eyebrow">{{ $membership->scope_type->label() }}</p>
                                <h2>{{ $membership->contract->name }}</h2>
                            </div>
                            <span class="account-contracts-workspace__status">{{ $expired ? 'Просрочено' : 'Ожидает подтверждения' }}</span>
                        </div>
                        @if($membership->contract->expires_at)<p>Срок: {{ $membership->contract->expires_at->format('d.m.Y H:i') }}</p>@endif
                        @php($legacyTeam = $membership->scope_type->value === 'team' && $membership->contract->comment !== \App\Modules\Contract\Application\Services\EntityContractManager::COMMENT_MARKER)
                        @if($legacyTeam && ($team = $groupTeams->get($membership->scope_id)))
                            <a class="account-contracts-workspace__text-link" href="{{ route($direction === 'incoming' ? 'teams.show' : 'teams.management', $team->routeIdentifier()) }}">{{ $direction === 'incoming' ? 'Открыть приглашение в команду' : 'Управление приглашениями команды' }}</a>
                        @elseif($direction === 'incoming')
                            <a class="account-contracts-workspace__text-link" href="{{ route('account.contracts.show', $membership->contract_id) }}">Рассмотреть условия контракта</a>
                        @else
                            <a class="account-contracts-workspace__text-link" href="{{ route('account.contracts.manage', $membership->id) }}">Управление контрактом</a>
                        @endif
                    </article>
                @endforeach
            </div>
            {{ $groupRecords->links() }}
        @endif
    @endif
</div>
