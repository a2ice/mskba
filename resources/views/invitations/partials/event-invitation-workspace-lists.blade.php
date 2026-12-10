    <section class="panel participation-management__card" id="invitation-links">
        <div class="section-heading participation-management__list-heading">
            <h2>Ссылки на приглашение</h2>
            @if($canCreate)<a class="button secondary" href="#create-invite-link">Создать</a>@endif
        </div>
        @foreach($sharedLinks as $source)
            @php
                $active = $source->isActive() && !$event->isClosed() && $event->status->value !== 'cancelled';
                $own = in_array((int) $source->created_by_user_id, $issuerIdentityIds, true);
            @endphp
            <article class="event-invite-link-record" data-invite-link-record data-invite-record-key="shared-{{ $source->id }}">
                <div class="event-invite-link-record__info">
                    <div class="event-invite-link-record__heading">
                        <div class="event-invite-link-record__title"><strong>Общая ссылка №{{ $source->id }}</strong> <span class="badge">{{ $active ? 'Активна' : ($source->revoked_at ? 'Отозвана' : ($source->isActive() ? 'Недоступна' : 'Истекла')) }}</span></div>
                        @if($active && $own && $canCreate)
                            @include('components.event-invitation-link-revoke',['recordKind'=>'shared','recordId'=>$source->id])
                        @endif
                    </div>
                    <p class="muted">Создана {{ $source->created_at->format('d.m H:i') }} · {{ $source->expires_at ? 'до '.$source->expires_at->format('d.m H:i') : 'до закрытия мероприятия' }}</p>
                    @unless($own)<p class="muted">Ссылка другого организатора или участника</p>@endunless
                    <div class="event-invite-history-counts">
                        <button type="button" class="button ghost" data-history-filter="visits" aria-expanded="false"><strong>{{ $source->visits_count }}</strong> Переходы</button>
                        <button type="button" class="button ghost" data-history-filter="invitations" aria-expanded="false"><strong>{{ $source->invitations_count }}</strong> Приглашения</button>
                        <button type="button" class="button ghost" data-history-filter="joined" aria-expanded="false"><strong>{{ $source->joined_count }}</strong> Вступили</button>
                    </div>
                </div>
                @if($active && $own && $canCreate)
                    @include('components.event-invitation-link-record-actions',['recordUrl'=>route('event-shared-invitations.show',$source->token_ciphertext),'recordKind'=>'shared','recordId'=>$source->id])
                @endif
                @include('components.event-invitation-link-history', ['source'=>$source])
            </article>
        @endforeach
        @foreach($individualLinks as $source)
            @php($active = $canCreate && $source->canManageLink() && !$source->isExpired())
            <article class="event-invite-link-record" data-invite-link-record data-invite-record-key="individual-{{ $source->id }}">
                <div class="event-invite-link-record__info">
                    <div class="event-invite-link-record__heading">
                        <div class="event-invite-link-record__title"><strong>Индивидуальная ссылка №{{ $source->id }}</strong> <span class="badge">{{ $source->invitationStatusLabel() }}</span></div>
                        @if($active)
                            @include('components.event-invitation-link-revoke',['recordKind'=>'individual','recordId'=>$source->id])
                        @endif
                    </div>
                    <p class="muted">Создана {{ $source->created_at->format('d.m H:i') }} · {{ $source->expiryLabel() }}</p>
                </div>
                @if($active)
                    @include('components.event-invitation-link-record-actions',['recordUrl'=>$source->token_ciphertext ? route('event-invitations.show',$source->token_ciphertext) : null,'recordKind'=>'individual','recordId'=>$source->id])
                @endif
            </article>
        @endforeach
        @if($sharedLinks->isEmpty() && $individualLinks->isEmpty())<p class="muted">Ссылок пока нет.</p>@endif
        {{ $sharedLinks->links() }} {{ $individualLinks->links() }}
    </section>
    <section class="panel participation-management__card">
        <div class="section-heading participation-management__list-heading">
            <h2>Мои отправленные приглашения</h2>
            <a class="button secondary" href="{{ route('account.invitations', ['direction' => 'outgoing']) }}">Все исходящие приглашения</a>
        </div>
        @forelse($records as $record)
            <article class="participation-management__record" id="sent-invitation-{{ $record->id }}">
                <div><a class="participation-management__record-title" data-invitation-details-open href="{{ route('account.invitations.show', $record->public_id) }}">Приглашение №{{ $record->id }}</a> <span class="badge">{{ $record->invitationStatusLabel() }}</span></div>
                <x-invitation-peer :peer="$invitationPeers[$record->id]" />
                <a class="button secondary" data-invitation-details-open href="{{ route('account.invitations.show', $record->public_id) }}">Подробнее</a>
            </article>
        @empty
            <p class="muted">Приглашений пока нет.</p>
        @endforelse
        {{ $records->links() }}
    </section>
