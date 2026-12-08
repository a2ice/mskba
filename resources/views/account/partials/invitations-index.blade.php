<div class="account-contracts-workspace invitation-workspace">
    @if(session('status'))<p role="status">{{ session('status') }}</p>@endif
    @if($errors->any())<p role="alert">{{ $errors->first() }}</p>@endif
    @if($selected)
        <p><a class="account-contracts-workspace__text-link" href="{{ route('account.invitations', ['direction' => $incoming ? 'incoming' : 'outgoing']) }}">Все приглашения</a></p>
        <article class="account-contracts-workspace__card">
            <div class="account-contracts-workspace__card-head">
                <div>
                    <p class="account-contracts-workspace__eyebrow">{{ $types[$selected->purpose] }}</p>
                    <h2>{{ $selected->isExternalRentalEventLink() ? 'Привязка аренды к мероприятию' : ($selected->isPersonalFriend() ? ($peerLabel ?: 'Приглашение в друзья') : ($selected->isSectionTrainee() ? ($section?->name ?: 'Приглашение в секцию') : ($event?->title ?: 'Приглашение на мероприятие'))) }}</h2>
                </div>
                <span class="account-contracts-workspace__status {{ $selected->status === 'completed' ? 'is-active' : '' }}">{{ $selected->invitationStatusLabel() }}</span>
            </div>
            <p>{{ $incoming ? 'Входящее' : 'Исходящее' }} · №{{ $selected->id }}</p>
            <p>Создано: {{ $selected->created_at?->format('d.m.Y H:i') }} · Действует до {{ $selected->expires_at->format('d.m.Y H:i') }}</p>
            @if($selected->isEventParticipation() && $event)
                <p>{{ $event->starts_at?->setTimezone(config('app.timezone'))->format('d.m.Y H:i') ?? 'Дата и время уточняются' }}{{ $event->ends_at ? '–'.$event->ends_at->setTimezone(config('app.timezone'))->format('H:i') : '' }}</p>
                <p>{{ $event->venue?->name ?? 'Место уточняется' }}@if($event->court) · {{ $event->court->name }}@endif</p>
                @if($event->description)<p>{{ $event->description }}</p>@endif
            @endif
            @if($selected->isExternalRentalEventLink() && $rentalLinkContext)
                @if($rentalLinkContext['event_title'])<p>Мероприятие: {{ $rentalLinkContext['event_title'] }}</p>@endif
                <p>{{ $rentalLinkContext['venue'] }} · {{ $rentalLinkContext['court'] }}</p>
                <p>{{ \Carbon\CarbonImmutable::parse($rentalLinkContext['starts_at'])->setTimezone(config('app.timezone'))->format('d.m.Y H:i') }}–{{ \Carbon\CarbonImmutable::parse($rentalLinkContext['ends_at'])->setTimezone(config('app.timezone'))->format('d.m.Y H:i') }} · {{ \App\Modules\Event\Domain\Enums\VenueBookingScopeEnum::from($rentalLinkContext['scope'])->label() }}</p>
                <p>Принятие связывает существующие записи. Публикация, участники, условия аренды и платежи не меняются.</p>
            @endif
            @if($canInviteFriend ?? false)
                <p><a class="account-contracts-workspace__primary" href="{{ route('events.participation-invitations.index', $event->routeIdentifier()) }}">Пригласить друга</a></p>
            @endif
            @if($selected->status === 'completed' && ($participationReconfirmation ?? null) !== null)
                <p>Условия мероприятия обновлены. Подтвердите участие повторно.</p>
                <form method="POST" action="{{ route('account.invitations.respond', $selected->public_id) }}">
                    @csrf
                    <input type="hidden" name="confirmation_version" value="{{ $participationReconfirmation['version'] }}">
                    @if($terms = $participationReconfirmation['cost_terms'])
                        <input type="hidden" name="cost_terms_version" value="{{ $terms['version'] }}">
                        <p><label><input type="checkbox" name="cost_acknowledged" value="1" required> Согласен со стоимостью {{ number_format($terms['amount_minor'] / 100, 2, ',', ' ') }} ₽.</label></p>
                    @endif
                    <button class="account-contracts-workspace__primary" name="decision" value="reconfirm">Подтвердить участие</button>
                    <button class="account-contracts-workspace__secondary" name="decision" value="decline_reconfirmation" formnovalidate>Не пойду</button>
                </form>
            @elseif($selected->status === 'completed' && $selected->isEventParticipation() && $event && ($event->status->value === 'draft' || !$event->starts_at || !$event->venue_id))
                <p>Предварительное участие подтверждено. После уточнения места и времени потребуется повторное подтверждение.</p>
            @elseif($selected->status === 'completed' && ($gameParticipationResult ?? null) !== null)
                @if($gameParticipationResult['participation_confirmed'])
                    <p>Приглашение принято. Участие в игре подтверждено.</p>
                @elseif($gameParticipationResult['admission_active'])
                    <p>Приглашение принято. Вы включены в пул игроков; участие в составе подтвердится после формирования сторон.</p>
                @else
                    <p>Приглашение было принято, но игровой допуск больше не действует.</p>
                @endif
            @elseif($selected->status === 'completed')
                <p>{{ $selected->isExternalRentalEventLink() ? 'Связь была подтверждена.' : ($selected->isPersonalFriend() ? 'Приглашение в друзья было принято.' : ($selected->isSectionTrainee() ? 'Приглашение принято. Членство было активировано при принятии.' : ($selected->isEventAttendance() ? 'Фактическое участие подтверждено.' : 'Приглашение принято. Участие было подтверждено при принятии.'))) }}</p>
            @elseif($incoming && $selected->canManageLink() && !$selected->isExpired())
                @if($ready)
                    <form method="POST" action="{{ route('account.invitations.respond', $selected->public_id) }}">
                        @csrf
                        @if($selected->isPersonalFriend())<p><label><input type="checkbox" name="friend_acknowledged" value="1"> Согласен добавить друг друга в доверенные списки. Приглашение не предоставляет административных полномочий.</label></p>@endif
                        @if($selected->isSectionTrainee())<p>Принятие добавляет вас в постоянный состав секции, но не оформляет покупку абонемента или оплату занятий.</p>@endif
                        @if($selected->isEventParticipation() && ($participationCostTerms ?? null))
                            <p>Стоимость участия: {{ number_format($participationCostTerms['amount_minor'] / 100, 2, ',', ' ') }} ₽.</p>
                            @if($participationCostTerms['comment'])<p>{{ $participationCostTerms['comment'] }}</p>@endif
                            <input type="hidden" name="cost_terms_version" value="{{ $participationCostTerms['version'] }}">
                            <p><label><input type="checkbox" name="cost_acknowledged" value="1"> Согласен со стоимостью. Принятие приглашения не является оплатой; расчёт производится отдельно.</label></p>
                        @endif
                        @if($selected->isEventParticipation() && ($standaloneAdmission ?? false))
                            <p>Принятие добавляет вас в пул игроков. Составы и участие утверждаются отдельно.</p>
                        @endif
                        @if($trustRecording)
                            <p><label><input type="checkbox" name="trust_acknowledged" value="1"> При принятии приглашения вы и организатор добавляетесь в доверенные списки друг друга, если связь не удалена и не заблокирована.</label></p>
                        @endif
                        @if($selected->isExternalRentalEventLink() && $rentalLinkContext['direction'] === 'organizer')
                            <label>Подтверждённая внешняя аренда
                                <select name="rental_choice">
                                    <option value="">Выберите запись</option>
                                    @foreach($rentalLinkContext['candidates'] as $candidate)
                                        <option value="{{ $candidate['key'] }}:{{ $candidate['version'] }}">{{ $candidate['label'] }}</option>
                                    @endforeach
                                </select>
                            </label>
                        @endif
                        <button @disabled($selected->isExternalRentalEventLink() && $rentalLinkContext['direction'] === 'organizer' && !$rentalLinkContext['candidates']) class="account-contracts-workspace__primary" name="decision" value="accept" type="submit">{{ $selected->isEventAttendance() ? 'Подтвердить фактическое участие' : 'Принять' }}</button>
                        @if($selected->isEventParticipation() || $selected->isSectionTrainee() || $selected->isPersonalFriend() || $selected->isExternalRentalEventLink())
                            <button class="account-contracts-workspace__secondary" name="decision" value="interested" type="submit">Подумаю</button>
                            <button class="account-contracts-workspace__secondary" name="decision" value="decline" type="submit">Отказаться</button>
                        @endif
                    </form>
                @else
                    <p>Для принятия приглашения необходимо <a href="{{ route('account.confirmation') }}">подтвердить аккаунт</a>. После подтверждения вернитесь к приглашению.</p>
                @endif
            @elseif(!$incoming && $selected->canRevokeLink())
                @if($telegramLink ?? null)
                    <label class="field-group">Ссылка для адресата в Telegram<input readonly value="{{ $telegramLink }}" onclick="this.select()"></label>
                @endif
                <form method="POST" action="{{ route('account.invitations.respond', $selected->public_id) }}">
                    @csrf
                    <button class="account-contracts-workspace__secondary" name="decision" value="revoke" type="submit">Аннулировать</button>
                </form>
            @endif
        </article>
        @if($dialogVisible)
            <section class="account-contracts-workspace__card invitation-workspace__conversation">
                <h2>Обсуждение приглашения</h2>
                <p>Личный диалог отправителя и получателя. Сообщения не публикуются в чате мероприятия.</p>
                @forelse($dialogMessages as $message)
                    <article class="invitation-workspace__message">
                        <p><strong>{{ in_array((int) $message->sender_user_id, $dialogViewerIds, true) ? 'Вы' : 'Собеседник' }}</strong> · {{ $message->created_at->format('d.m.Y H:i') }}</p>
                        <p style="white-space: pre-wrap; overflow-wrap: anywhere">{{ $message->body }}</p>
                    </article>
                @empty
                    <p>Сообщений пока нет.</p>
                @endforelse
                @if($dialogWritable)
                    <form method="POST" action="{{ route('account.invitations.messages.store', $selected->public_id) }}">
                        @csrf
                        <label class="field-group">Сообщение<textarea data-message-submit-shortcut name="body" required maxlength="2000" rows="3">{{ old('body') }}</textarea>
    @include('components.message-submit-hint')</label>
                        <button class="account-contracts-workspace__primary" type="submit">Отправить</button>
                    </form>
                @else
                    <p>Отправка сообщений недоступна с учётом статуса приглашения и настроек приватности.</p>
                @endif
            </section>
        @endif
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
