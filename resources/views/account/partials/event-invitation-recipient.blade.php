@php
    $pendingResponse = $ready && $selected->canManageLink() && !$selected->isExpired();
    $wallVisible = app(\App\Modules\Social\Application\Services\SocialWallService::class)->canViewEvent($event, auth()->user())
        || app(\App\Modules\Invitation\Application\Services\InvitationDiscussionAccess::class)->allows($event, auth()->user(), $selected->public_id);
    $questionTarget = $event->hasEnded() ? null : ($wallVisible ? '#event-discussion' : ($dialogVisible ? '#invitation-private-discussion' : null));
    $needsReconfirmation = ($participationReconfirmation ?? null) !== null;
    $gameReceipt = $gameParticipationResult ?? null;
    $confirmedReceipt = $selected->status === 'completed' && !$needsReconfirmation
        && ($gameReceipt === null || $gameReceipt['participation_confirmed']);
    $preliminary = $event->status->value === 'draft' || !$event->starts_at || !$event->venue_id;
@endphp
<x-event-invitation-landing :event="$event" :cost-terms="$landingCostTerms ?? $participationCostTerms ?? ($participationReconfirmation['cost_terms'] ?? null)" :invitation-context="$selected->public_id">
    @if($pendingResponse)
        <x-slot:actions>
            <button type="button" class="button primary" data-invitation-open="invitation-accept"><svg aria-hidden="true"><use href="#check"/></svg><span><span class="event-invitation-landing__long">{{ $event->hasEnded() ? 'Подтвердить участие' : 'Принять участие' }}</span><span class="event-invitation-landing__short">{{ $event->hasEnded() ? 'Подтвердить' : 'Принять' }}</span></span></button>
            @unless($event->hasEnded())<button class="button secondary" form="invitation-maybe" name="decision" value="interested" type="submit"><svg aria-hidden="true"><use href="#clock"/></svg><span>Подумаю</span></button>@endunless
            <button type="button" class="button secondary" data-invitation-open="invitation-decline"><svg aria-hidden="true"><use href="#close"/></svg><span>Отклонить</span></button>
            @if($questionTarget)<a class="button secondary" href="{{ $questionTarget }}" data-invitation-question><svg aria-hidden="true"><use href="#message"/></svg><span>Уточнить</span></a>@endif
        </x-slot:actions>
    @elseif($confirmedReceipt && ($canInviteFriend ?? false))
        <x-slot:actions>
            <a class="button primary" href="{{ route('events.participation-invitations.index', $event->routeIdentifier()) }}">Пригласить друга</a>
            @if($questionTarget)<a class="button secondary" href="{{ $questionTarget }}" data-invitation-question>Обсуждение</a>@endif
        </x-slot:actions>
    @endif
    <x-flash-banner />
    @if($errors->any())<div class="panel event-invitation-landing__panel" role="alert">{{ $errors->first() }}</div>@endif
    @if($pendingResponse && isset($invitationPeer))
        <div class="panel event-invitation-landing__panel"><x-invitation-peer :peer="$invitationPeer" :incoming="true" /></div>
    @endif
    @if($pendingResponse)
        <form id="invitation-maybe" method="POST" action="{{ route('account.invitations.respond', $selected->public_id) }}" hidden>@csrf</form>
        @if($preliminary)
            <div class="panel event-invitation-landing__panel"><p>Это предварительное приглашение. После уточнения условий потребуется повторное подтверждение участия.</p></div>
        @endif
        @if($selected->interested_at && !$event->hasEnded())
            <p class="muted" role="status">Ваш ответ: «Подумаю». Приглашение остаётся действующим.</p>
        @endif
        <dialog class="mskba-modal app-event-dialog" id="invitation-accept" aria-labelledby="invitation-accept-title">
            <header class="mskba-modal__header"><h2 id="invitation-accept-title">Принять приглашение</h2><button type="button" class="icon-button" data-invitation-close aria-label="Закрыть"><svg aria-hidden="true"><use href="#close"/></svg></button></header>
            <form method="POST" action="{{ route('account.invitations.respond', $selected->public_id) }}">
                @csrf
                <div class="mskba-modal__body mskba-scroll">
                    <p>Подтвердите участие в мероприятии.</p>
                    @if($participationCostTerms)
                        <p>Стоимость участия: {{ number_format($participationCostTerms['amount_minor'] / 100, 2, ',', ' ') }} ₽.</p>
                        @if($participationCostTerms['comment'])<p>{{ $participationCostTerms['comment'] }}</p>@endif
                        <input type="hidden" name="cost_terms_version" value="{{ $participationCostTerms['version'] }}">
                        <label class="check-label"><input type="checkbox" name="cost_acknowledged" value="1" required><span>Согласен со стоимостью. Принятие приглашения не является оплатой; расчёт производится отдельно.</span></label>
                    @endif
                    @if(($standaloneAdmission ?? false) && !$event->hasEnded())<p>Принятие добавляет вас в пул игроков. Составы и участие утверждаются отдельно.</p>@endif
                    @if($trustRecording)<label class="check-label"><input type="checkbox" name="trust_acknowledged" value="1" required><span>Согласен на взаимную доверенную связь, если она разрешена.</span></label>@endif
                </div>
                <footer class="mskba-modal__footer"><button type="button" class="button secondary" data-invitation-close>Отмена</button><button type="submit" class="button primary" name="decision" value="accept">{{ $event->hasEnded() ? 'Подтвердить участие' : 'Принять участие' }}</button></footer>
            </form>
        </dialog>
        <dialog class="mskba-modal app-event-dialog" id="invitation-decline" aria-labelledby="invitation-decline-title">
            <header class="mskba-modal__header"><h2 id="invitation-decline-title">Отклонить приглашение?</h2><button type="button" class="icon-button" data-invitation-close aria-label="Закрыть"><svg aria-hidden="true"><use href="#close"/></svg></button></header>
            <form method="POST" action="{{ route('account.invitations.respond', $selected->public_id) }}">
                @csrf
                <div class="mskba-modal__body mskba-scroll"><label class="field-group">Причина (необязательно)<textarea name="decline_reason" rows="3" maxlength="300" placeholder="Например, не подходит время">{{ old('decline_reason') }}</textarea></label><p class="muted">Причину увидит отправитель приглашения.</p></div>
                <footer class="mskba-modal__footer"><button type="button" class="button secondary" data-invitation-close>Отмена</button><button type="submit" class="button primary" name="decision" value="decline">Отклонить</button></footer>
            </form>
        </dialog>
        @unless($event->hasEnded())<div class="invitation-workspace">@include('account.partials.invitation-conversation')</div>@endunless
    @else
        @include('account.partials.invitations-index')
    @endif
    @if(($showInvitationSuccess ?? false) && $confirmedReceipt && !$preliminary)
        <dialog class="mskba-modal app-event-dialog" id="invitation-success" aria-labelledby="invitation-success-title" data-invitation-auto-open>
            <header class="mskba-modal__header"><h2 id="invitation-success-title">Вы участвуете!</h2><button type="button" class="icon-button" data-invitation-close aria-label="Закрыть"><svg aria-hidden="true"><use href="#close"/></svg></button></header>
            <div class="mskba-modal__body mskba-scroll">
                <p>{{ $event->hasEnded() ? 'Ваше фактическое участие подтверждено.' : 'Вы успешно присоединились к мероприятию.' }}</p>
                @if($canInviteFriend ?? false)<div class="event-invitation-landing__friend"><svg aria-hidden="true"><use href="#user"/></svg><div><strong>Пригласить друга?</strong><p>Вместе играть ещё интереснее.</p></div></div>@endif
            </div>
            <footer class="mskba-modal__footer"><button type="button" class="button secondary" data-invitation-close>Закрыть</button>@if($canInviteFriend ?? false)<a class="button primary" href="{{ route('events.participation-invitations.index', $event->routeIdentifier()) }}">Пригласить</a>@endif</footer>
        </dialog>
    @endif
</x-event-invitation-landing>
