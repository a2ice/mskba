@extends('theme::layouts.app', ['title' => 'Приглашение на мероприятие'])

@section('content')
@if(app(\App\Presentation\Theming\ThemeResolver::class)->active() === 'mskba_app' && $pending && $addressed)
    <x-event-invitation-landing :event="$event" :cost-terms="$costTerms" invitation-context="external">
        <x-slot:actions>
                <button class="button primary" type="submit" form="external-invitation-response" name="decision" value="accept"><svg aria-hidden="true"><use href="#check"/></svg><span><span class="event-invitation-landing__long">{{ $event->hasEnded() ? 'Подтвердить участие' : 'Принять участие' }}</span><span class="event-invitation-landing__short">{{ $event->hasEnded() ? 'Подтвердить' : 'Принять' }}</span></span></button>
                @unless($event->hasEnded())<button class="button secondary" type="submit" form="external-invitation-response" name="decision" value="interested"><svg aria-hidden="true"><use href="#clock"/></svg><span>Подумаю</span></button>@endunless
                <button class="button secondary" type="button" data-invitation-open="external-invitation-decline"><svg aria-hidden="true"><use href="#close"/></svg><span>Отклонить</span></button>
                @if(!$event->hasEnded() && (app(\App\Modules\Social\Application\Services\SocialWallService::class)->canViewEvent($event, auth()->user()) || app(\App\Modules\Invitation\Application\Services\InvitationDiscussionAccess::class)->allows($event, auth()->user(), 'external', request()->session()->get('account_invitation_token'))))
                    <a class="button secondary" href="#event-discussion" data-invitation-question><svg aria-hidden="true"><use href="#message"/></svg><span>Уточнить</span></a>
                @endif
        </x-slot:actions>
        <form id="external-invitation-response" method="POST" action="{{ route('event-invitations.begin') }}" hidden>
            @csrf
            <input type="hidden" name="invitation_form_key" value="{{ $formKey }}">
        </form>
        <dialog class="mskba-modal app-event-dialog" id="external-invitation-decline" aria-labelledby="external-invitation-decline-title">
            <header class="mskba-modal__header"><h2 id="external-invitation-decline-title">Отклонить приглашение?</h2><button type="button" class="icon-button" data-invitation-close aria-label="Закрыть"><svg aria-hidden="true"><use href="#close"/></svg></button></header>
            <form method="POST" action="{{ route('event-invitations.begin') }}">
                @csrf
                <input type="hidden" name="invitation_form_key" value="{{ $formKey }}">
                <div class="mskba-modal__body mskba-scroll"><label class="field-group">Причина (необязательно)<textarea name="decline_reason" rows="3" maxlength="300">{{ old('decline_reason', $declineReason ?? '') }}</textarea></label><p class="muted">Причину увидит отправитель после подтверждения отказа.</p></div>
                <footer class="mskba-modal__footer"><button type="button" class="button secondary" data-invitation-close>Отмена</button><button type="submit" class="button primary" name="decision" value="decline">Продолжить</button></footer>
            </form>
        </dialog>
        @if($event->status->value === 'draft' || !$event->starts_at || !$event->venue_id || $intent !== null || $errors->any() || ($costTerms['comment'] ?? null))
            <section class="panel event-invitation-landing__panel">
                @if($event->status->value === 'draft' || !$event->starts_at || !$event->venue_id)<p>Это предварительное приглашение. После уточнения условий потребуется повторное подтверждение участия.</p>@endif
                @if($costTerms['comment'] ?? null)<p>{{ $costTerms['comment'] }}</p>@endif
                @include('invitations.partials.participation-link-flow', ['landingMode'=>true])
                @if($errors->any())<p role="alert">{{ $errors->first() }}</p>@endif
            </section>
        @endif
    </x-event-invitation-landing>
@else
<section class="section app-invitation" aria-labelledby="invitation-heading">
    <div class="container app-invitation__container">
        <h1 id="invitation-heading" class="app-invitation__title">Приглашение на мероприятие</h1>
        <div class="panel app-invitation__panel">
            @if(!$pending)
                <p>Приглашение больше не действует. Обратитесь к организатору.</p>
            @else
                <h2>{{ $eventTitle ?: 'Персональное приглашение' }}</h2>
                @if($event->hasEnded())<p>Мероприятие уже состоялось. <a href="{{ route('events.show', $event->routeIdentifier()) }}">Подробнее</a></p>@endif
                <p>{{ $event->type->label() }} · {{ $eventStartsAt?->setTimezone(config('app.timezone'))->format('d.m.Y H:i') ?? ($event->draft_date ? $event->draft_date->format('d.m.Y').' · Время уточняется' : 'Дата уточняется') }}@if($event->ends_at) – {{ $event->ends_at->setTimezone(config('app.timezone'))->format('H:i') }}@endif</p>
                <p>{{ $event->venue?->name ?? 'Место уточняется' }}@if($event->court) · {{ $event->court->name }}@endif @if($event->venue?->raw_address) · {{ $event->venue->raw_address }}@endif</p>
                @if($event->organizerActor?->user)<p>Организатор: {{ $event->organizerActor->user->profile?->first_name ?: $event->organizerActor->user->username }}</p>@endif
                @if($event->description)<p style="white-space: pre-line">{{ $event->description }}</p>@endif
                @if($event->max_participants)<p>Лимит участников: {{ $event->max_participants }}</p>@endif
                @foreach($event->games as $game)<p>{{ $game->title ?: 'Игра' }} · {{ $game->formatLabel() }}</p>@endforeach
                @if($costTerms)<p>Стоимость участия: {{ number_format($costTerms['amount_minor'] / 100, 2, ',', ' ') }} ₽</p>@if($costTerms['comment'])<p>{{ $costTerms['comment'] }}</p>@endif @elseif($event->is_paid)<p>Стоимость уточняется</p>@else<p>Участие бесплатное</p>@endif
                @if($event->status->value === 'draft' || !$event->starts_at || !$event->venue_id)<p>Это предварительное приглашение. После уточнения условий потребуется повторное подтверждение участия.</p>@endif
                @include('invitations.partials.participation-link-flow', ['landingMode'=>false])
                @if($addressed && $event->hasEnded())@include('components.event-invitation-report-legacy',['legacyInvitationContext'=>'external'])@endif
            @endif
            @if($errors->any())<p role="alert">{{ $errors->first() }}</p>@endif
        </div>
    </div>
</section>
@endif
@endsection
