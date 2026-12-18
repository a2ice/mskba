@extends('theme::layouts.app', ['title' => 'Привязка внешней аренды', 'breadcrumbs' => [
    ['label' => 'Аккаунт', 'url' => route('account')],
    ['label' => 'Привязка внешней аренды', 'url' => null],
]])
@section('content')
<section class="container app-account-section__inner" style="padding-block:24px">
    <header class="app-account-section__heading">
        <h1>Привязать мероприятие</h1>
        <p>{{ $venue->name }} · {{ $court->publicName() }} · {{ \App\Support\PublicDate::label($booking->starts_at->setTimezone(config('app.timezone')), ' H:i') }}–{{ $booking->ends_at->setTimezone(config('app.timezone'))->format('H:i') }} · {{ $booking->scope->label() }}</p>
        <p>Выберите публичное мероприятие с точно совпадающими местом и временем. Организатор должен подтвердить связь.</p>
    </header>
    @if($errors->any())<p role="alert">{{ $errors->first() }}</p>@endif
    @forelse($events as $candidate)
        <article class="panel" style="padding:16px">
            <h2>{{ $candidate['title'] }}</h2>
            <form method="POST" action="{{ route('account.venues.schedule-studio.external-rentals.propose-link', ['venue' => $venue->id, 'record' => $recordKey]) }}">
                @csrf
                <input type="hidden" name="court_id" value="{{ $court->id }}">
                <input type="hidden" name="version" value="{{ $version }}">
                <input type="hidden" name="event_id" value="{{ $candidate['id'] }}">
                <button class="button primary" type="submit">Предложить привязку</button>
            </form>
        </article>
    @empty
        <p>Нет подходящих публичных мероприятий. Организатор может сам запросить подтверждение внешней аренды.</p>
    @endforelse
</section>
@endsection
