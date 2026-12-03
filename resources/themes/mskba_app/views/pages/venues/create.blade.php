@extends('theme::layouts.app', [
    'title' => 'Добавить площадку',
    'breadcrumbs' => [
        ['label' => 'Площадки', 'url' => route('venues')],
        ['label' => 'Добавить площадку', 'url' => null],
    ],
])

@section('content')
    @auth
        @include('theme::pages.venues.partials.creator-landing', ['types' => $types, 'metros' => $metros])
    @else
        <section class="container app-category">
            <h1>Добавить площадку</h1>
            <div class="panel app-venue-create__page">
                <p>Чтобы добавить площадку, войдите в аккаунт. После входа вернитесь на эту страницу.</p>
                <a class="button primary" href="{{ route('account') }}">Перейти в личный кабинет</a>
            </div>
        </section>
    @endauth
@endsection
