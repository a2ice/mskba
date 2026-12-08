@props(['title' => 'Загрузка', 'message' => 'Подготавливаем страницу…', 'fallbackUrl' => null])
<section class="app-loading-layer" data-app-loading-layer data-telegram-bootstrap-screen aria-labelledby="app-loading-title">
    <div class="app-loading-layer__content">
        <div class="app-loading-layer__brand" aria-label="MSKBA">
            <span class="app-header-mark" aria-hidden="true"></span><span>MSK<span class="app-loading-layer__brand-accent">BA</span></span>
        </div>
        <span class="app-loading-layer__spinner" data-loading-spinner aria-hidden="true"></span>
        <span class="app-loading-layer__error-icon" data-loading-error-icon aria-hidden="true" hidden>!</span>
        <h1 class="app-loading-layer__title" id="app-loading-title" data-loading-title>{{ $title }}</h1>
        <p class="app-loading-layer__status" data-loading-status data-telegram-bootstrap-status role="status" aria-live="polite">{{ $message }}</p>
        <div class="app-loading-layer__actions" data-loading-actions hidden>
            <button type="button" class="button primary" data-loading-retry>Повторить попытку</button>
            @if($fallbackUrl)<a class="button secondary" href="{{ $fallbackUrl }}" data-loading-fallback hidden>Перейти на сайт</a>@endif
        </div>
        <noscript><p>Для запуска Mini App необходимо включить JavaScript.</p></noscript>
    </div>
</section>
