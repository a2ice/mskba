@extends(config('court-game.local_experiment', false) ? 'theme::layouts.court' : 'theme::layouts.app')
@section('content')
    <section class="container section" data-court-3d-page data-return-url="{{ $returnUrl }}">
        <div class="app-loading-layer" data-court-3d-loading role="status" aria-live="polite">
            <div class="app-loading-layer__content">
                <span class="app-loading-layer__ball" aria-hidden="true"></span>
                <div class="app-loading-layer__title">Загружаем 3D-зал</div>
                <p class="app-loading-layer__status">Подготавливаем площадку, текстуры и игроков…</p>
                <a class="button secondary" href="{{ $returnUrl }}">Вернуться в зал</a>
            </div>
        </div>
        @include('venues.partials.public-court-scene', ['preview' => $preview, 'gameCourtId' => $court['id']])
        <noscript>Для игры необходим JavaScript. <a href="{{ $returnUrl }}">Вернуться на страницу зала</a></noscript>
    </section>
@endsection
