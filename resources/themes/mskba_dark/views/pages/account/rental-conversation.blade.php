@extends('theme::layouts.section-sidebar', [
    'title' => 'Переписка по аренде', 'sectionId' => 'account', 'sectionClass' => 'account-section',
    'contentTitle' => 'Переписка по аренде', 'sidebarLabel' => 'Навигация аккаунта',
    'wrapSidebarPanel' => false, 'sidebarPartial' => 'theme::partials.account.sidebar',
])

@section('section-content')
<a href="{{ route('account.notifications') }}" class="fc-link">Все сообщения</a>
<h2>{{ $card['name'] }}</h2>
<p>{{ $card['rental_title'] }}</p>
@include('account.partials.external-rental-claim', ['buttonClass' => 'btn btn--primary'])
@if($hasMore)
    <a href="{{ route('account.rental-conversations.show', ['edge' => $edge, 'before_id' => $messages->first()['id']]) }}">Предыдущие сообщения</a>
@endif
@if(request()->filled('before_id'))
    <a href="{{ route('account.rental-conversations.show', $edge) }}">К последним сообщениям</a>
@endif
<div role="log">
    @forelse($messages as $message)
        <div class="mb-3">
            <strong>{{ $message['is_own'] ? 'Вы' : 'Участник диалога' }}</strong>
            <p style="white-space:pre-wrap;overflow-wrap:anywhere">{{ $message['body'] }}</p>
            @if($message['attachment'] ?? null)<a href="{{ $message['attachment']['url'] }}" download>{{ $message['attachment']['name'] }}</a>@endif
            <small>{{ \App\Support\PublicDate::label(\Illuminate\Support\Carbon::parse($message['created_at'])->setTimezone(config('app.timezone')), ' H:i', true) }}</small>
        </div>
    @empty
        <p>Сообщений пока нет.</p>
    @endforelse
    @if(!request()->filled('before_id') && $messages->isNotEmpty())
        <div data-rental-read-end aria-hidden="true" style="height:1px"></div>
    @endif
</div>
@include('account.partials.rental-conversation-form', ['buttonClass' => 'btn btn--primary', 'formClass' => 'mb-3'])
@endsection
