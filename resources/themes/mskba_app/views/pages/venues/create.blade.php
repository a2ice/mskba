@extends('theme::layouts.app', [
    'title' => 'Добавить площадку',
    'breadcrumbs' => [
        ['label' => 'Площадки', 'url' => route('venues')],
        ['label' => 'Добавить площадку', 'url' => null],
    ],
])

@section('content')
    <section class="container app-category" aria-labelledby="venue-create-heading">
        <header class="app-category__header">
            <div>
                <h1 id="venue-create-heading">Добавить площадку</h1>
                <p>Расскажите сообществу о месте для игры в баскетбол.</p>
            </div>
        </header>
        <div class="panel app-venue-create__page">
            @auth
                @include('theme::pages.venues.partials.create-form', ['instance' => 'venue-page', 'types' => $types, 'metros' => $metros])
            @else
                <p>Чтобы добавить площадку, войдите в аккаунт. После входа вернитесь на эту страницу.</p>
                <a class="button primary" href="{{ route('account') }}">Перейти в личный кабинет</a>
            @endauth
        </div>
    </section>
@endsection
