@extends('theme::layouts.account', ['title' => 'Сообщения — Аренда', 'compactSidebar' => true])

@section('account-content')
<div class="app-message-workspace">
    @include('theme::pages.account.partials.conversation-rail')
    <section class="app-messages app-messages--thread" aria-label="Переписка по аренде">
        <header class="panel app-messages__thread-header">
            <a class="app-messages__back" href="{{ route('account.notifications') }}" aria-label="Все сообщения"><svg aria-hidden="true"><use href="#arrow"/></svg></a>
            <span class="app-messages__avatar" aria-hidden="true"><svg><use href="#message"/></svg></span>
            <div class="app-messages__thread-contact">
                <h2>{{ $card['name'] }}</h2>
                <p title="{{ $card['rental_title'] }}">{{ $card['rental_title'] }}</p>
            </div>
        </header>
        @include('account.partials.external-rental-claim', ['buttonClass' => 'button primary'])
        <div class="panel app-messages__chat-log" tabindex="0" role="region" aria-label="История переписки">
            @if($hasMore)
                <a class="button secondary" href="{{ route('account.rental-conversations.show', ['edge' => $edge, 'before_id' => $messages->first()['id']]) }}">Предыдущие сообщения</a>
            @endif
            @if(request()->filled('before_id'))
                <a href="{{ route('account.rental-conversations.show', $edge) }}">К последним сообщениям</a>
            @endif
            <div class="app-messages__history" role="log">
                @forelse($messages as $message)
                    <article class="app-messages__bubble app-messages__bubble--{{ $message['is_own'] ? 'outgoing' : 'incoming' }}">
                        <div class="app-messages__bubble-head"><strong>{{ $message['is_own'] ? 'Вы' : 'Участник диалога' }}</strong></div>
                        <p class="app-messages__bubble-body">{{ $message['body'] }}</p>
                        @if($message['attachment'] ?? null)<a href="{{ $message['attachment']['url'] }}" download>{{ $message['attachment']['name'] }}</a>@endif
                        <time class="app-messages__timestamp" datetime="{{ $message['created_at'] }}">{{ \App\Support\PublicDate::label(\Illuminate\Support\Carbon::parse($message['created_at'])->setTimezone(config('app.timezone')), ' H:i', true) }}</time>
                    </article>
                @empty
                    <p class="app-messages__thread-empty">Сообщений пока нет.</p>
                @endforelse
            </div>
            @if(!request()->filled('before_id') && $messages->isNotEmpty())
                <div data-rental-read-end aria-hidden="true" style="height:1px"></div>
            @endif
        </div>
        @include('account.partials.rental-conversation-form', ['buttonClass' => 'button primary', 'formClass' => 'panel app-messages__compose'])
    </section>
</div>
@endsection
