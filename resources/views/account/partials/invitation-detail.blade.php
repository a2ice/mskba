<div class="invitation-detail-content" data-invitation-detail-content data-detail-url="{{ route('account.invitations.show', $selected->public_id) }}">
        <article class="account-contracts-workspace__card">
            <div class="account-contracts-workspace__card-head">
                <div>
                    <p class="account-contracts-workspace__eyebrow">{{ $types[$selected->purpose] }}</p>
                    @php
                        $eventPageAccessible = $event && $selected->isEventParticipation()
                            && app(\App\Modules\Event\Application\UseCases\ShowEventHandler::class)->canView($event, app(\App\Modules\Identity\Application\Services\CurrentActorResolver::class)->resolveForRequest(request()))
                            && (!$event->isPreparationDraft() || auth()->user()?->canonical()->id === $event->organizerActor?->user?->canonical()->id);
                    @endphp
                    <h2>@if($eventPageAccessible)<a class="account-contracts-workspace__text-link" href="{{ route('events.show', $event->routeIdentifier()) }}">{{ $event->title ?: 'Мероприятие' }}</a>@else{{ $selected->isExternalRentalEventLink() ? 'Привязка аренды к мероприятию' : ($selected->isPersonalFriend() ? ($peerLabel ?: 'Приглашение в друзья') : ($selected->isSectionTrainee() ? ($section?->name ?: 'Приглашение в секцию') : ($event?->title ?: 'Приглашение на мероприятие'))) }}@endif</h2>
                </div>
                <span class="account-contracts-workspace__status {{ $selected->status === 'completed' ? 'is-active' : '' }}">{{ $selected->invitationStatusLabel() }}</span>
            </div>
            <p>{{ $incoming ? 'Входящее' : 'Исходящее' }} · №{{ $selected->id }}</p>
            @if(isset($invitationPeer))<x-invitation-peer :peer="$invitationPeer" :incoming="$incoming" />@endif
            <p>Создано: {{ $selected->created_at?->format('d.m.Y H:i') }} · {{ $selected->expires_at ? 'Действует до '.$selected->expiryLabel() : $selected->expiryLabel() }}</p>
            @if($selected->isEventParticipation() && $event)
                @if($event->hasEnded())<p>{{ $event->isClosed() ? 'Мероприятие закрыто' : 'Мероприятие уже состоялось' }}. @if($eventPageAccessible)<a href="{{ route('events.show', $event->routeIdentifier()) }}">Подробнее</a>@endif</p>@endif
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
            @if($selected->isEventParticipation() && $selected->status === 'declined' && ($reason = $selected->events()->where('event', 'declined')->first()?->details['reason'] ?? null))
                <p>Причина отказа: {{ $reason }}</p>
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
                        @if($selected->isEventParticipation() && ($standaloneAdmission ?? false) && !$event?->hasEnded())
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
                        <button @disabled($selected->isExternalRentalEventLink() && $rentalLinkContext['direction'] === 'organizer' && !$rentalLinkContext['candidates']) class="account-contracts-workspace__primary" name="decision" value="accept" type="submit">{{ $selected->isEventAttendance() || ($selected->isEventParticipation() && $event?->hasEnded()) ? 'Подтвердить фактическое участие' : 'Принять' }}</button>
                        @if($selected->isEventParticipation() || $selected->isSectionTrainee() || $selected->isPersonalFriend() || $selected->isExternalRentalEventLink())
                            @unless($selected->isEventParticipation() && $event?->hasEnded())<button class="account-contracts-workspace__secondary" name="decision" value="interested" type="submit">Подумаю</button>@endunless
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
                <form method="POST" action="{{ route('account.invitations.respond', $selected->public_id) }}" @if($selected->isEventParticipation()) data-invitation-revoke @endif>
                    @csrf
                    <button class="account-contracts-workspace__secondary" name="decision" value="revoke" type="submit">{{ $selected->isEventParticipation() ? 'Отозвать' : 'Аннулировать' }}</button>
                    <p role="alert" data-invitation-revoke-error hidden></p>
                </form>
            @endif
        </article>
        @if($selected->isEventParticipation() && $event?->hasEnded())
            @unless($eventInvitationLanding ?? false)@include('components.event-invitation-report-legacy', ['legacyInvitationContext'=>$selected->public_id])@endunless
        @else
            @include('account.partials.invitation-conversation')
        @endif
</div>
