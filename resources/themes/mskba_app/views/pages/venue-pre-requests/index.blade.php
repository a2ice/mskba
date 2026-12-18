@extends('theme::layouts.app', ['title' => 'Запросы на аренду'])
@section('content')
<section class="container app-rental-inbox">
    <header class="app-account-overview__intro"><h1>Запросы на аренду</h1></header>
    <nav class="app-rental-inbox__tabs" aria-label="Заявки на аренду">
        <a class="button secondary" href="{{ route('account.venue-bookings.index') }}">Мои бронирования</a>
        <a class="button secondary" href="{{ route('account.venue-bookings.inbox') }}">Входящие брони</a>
    </nav>
    <form method="GET" action="{{ url()->current() }}" class="personal-note-list-filter panel">
        @foreach(\Illuminate\Support\Arr::except(request()->query(), ['page','external_page','personal_tag_ids']) as $key => $value)
            @if(is_scalar($value))<input type="hidden" name="{{ $key }}" value="{{ $value }}">
            @elseif(is_array($value)) @foreach($value as $item) @if(is_scalar($item))<input type="hidden" name="{{ $key }}[]" value="{{ $item }}">@endif @endforeach @endif
        @endforeach
        @include('theme::components.personal-tag-filter')
        <button type="submit" class="button primary">Применить</button>
        <a class="button secondary" href="{{ request()->fullUrlWithoutQuery(['personal_tag_ids','page','external_page']) }}">Сбросить теги</a>
    </form>
    <div class="app-rental-inbox__list">
        @forelse($preRequests as $pre)
            <article class="panel app-rental-inbox__entry">
                <div class="app-rental-inbox__entry-head"><h2>{{ $pre->venue->name }} · {{ $pre->court->publicName() }}</h2>
                @include('theme::components.personal-note-mount', ['noteType' => 'venue_pre_request', 'noteId' => $pre->id, 'noteTitle' => $pre->venue->name, 'noteMode' => 'card'])</div>
                <p>{{ $pre->status->label() }} · {{ \App\Support\PublicDate::label($pre->starts_at->setTimezone(config('app.timezone')), ' H:i') }} · {{ $pre->requester->username }}</p>
                <a class="button primary" href="{{ route('account.venue-pre-requests.show', $pre) }}">Переписка и предложения</a>
                @if($studioUrl = app(\App\Modules\Venue\Application\Services\ScheduleStudioLink::class)->forRecord(auth()->user(), $pre, actor: app(\App\Modules\Identity\Application\Services\CurrentActorResolver::class)->resolveForRequest(request())))
                    <a class="button secondary" href="{{ $studioUrl }}">В расписании</a>
                @endif
            </article>
        @empty
            <p>Запросов на аренду пока нет.</p>
        @endforelse
    </div>
    {{ $preRequests->links() }}
</section>
@endsection
