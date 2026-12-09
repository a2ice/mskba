@extends('theme::layouts.app', ['title' => 'Приглашение на мероприятие'])
@section('content')
<section class="container participation-management">
    <div class="panel participation-management__card">
        <h1>Приглашение на мероприятие</h1>
        @if($event)
            <h2>{{ $event->title }}</h2>
            @if($event->hasEnded())<p>Мероприятие уже состоялось.</p>@endif
            <p>Откройте персональное приглашение, чтобы подтвердить участие или отказаться.</p>
            <form method="POST" action="{{ route('event-shared-invitations.begin') }}">
                @csrf
                <input type="hidden" name="source_id" value="{{ $sourceId }}">
                <button class="button primary" type="submit">Открыть приглашение</button>
            </form>
        @else
            <p>Приглашение больше не действует.</p>
        @endif
    </div>
</section>
@endsection
