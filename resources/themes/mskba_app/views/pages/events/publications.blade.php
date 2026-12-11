@extends('theme::layouts.app', ['title' => 'Публикации'])
@section('content')
<section class="app-account-section">
    <div class="container app-account-section__inner">
        @include('theme::pages.events.partials.publication-tabs')
        <header class="app-account-section__heading">
            <p><a href="{{ route('events.show', $event->routeIdentifier()) }}">← К мероприятию</a></p>
            <h1>Публикации</h1>
            <p>{{ $event->title }}</p>
        </header>
        @if(session('error'))<p role="alert">{{ session('error') }}</p>@else<x-flash-banner />@endif
        @if($errors->any())<div role="alert">@foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
        <form method="POST" action="{{ route('events.publications.update', $event->routeIdentifier()) }}">
            @csrf
            <section class="panel app-venue-block">
                @include('components.event-social-publication-fields', ['socialEvent' => $event, 'standalonePublications' => true])
                <div class="app-event-actions">
                    <button class="button primary" type="submit">{{ $event->telegramPublications()->exists() ? 'Применить' : 'Опубликовать' }}</button>
                    <a class="button secondary" href="{{ route('events.publications.show', $event->routeIdentifier()) }}">Обновить статус</a>
                </div>
            </section>
        </form>
    </div>
</section>
@endsection
