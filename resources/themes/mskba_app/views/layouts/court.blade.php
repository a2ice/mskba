@php
    $appearanceTheme = ($appearanceTheme ?? null) ?: app(\App\Presentation\Theming\DesignThemeManager::class)->current();
@endphp
<!DOCTYPE html>
<html lang="{{ config('seo.html_lang', 'ru') }}" data-design-theme="{{ $appearanceTheme->slug }}" data-appearance-mode="{{ $appearanceTheme->mode }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="{{ $appearanceTheme->colors['bg'] }}">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="mskba-authenticated" content="{{ auth()->check() ? '1' : '0' }}">
    @include('partials.seo.app-head', ['skipAnalytics' => true])
    @stack('meta')
    @include('partials.branding.favicon')
    @vite(['resources/themes/mskba_app/css/app.css', 'resources/themes/mskba_app/js/court-app.js'])
    <link id="mskba-appearance-css" rel="stylesheet" href="{{ app(\App\Presentation\Theming\DesignThemeManager::class)->cssUrl($appearanceTheme) }}">
    @stack('styles')
</head>
<body data-mskba-app-layout data-court-local-experiment="1">
    <div class="app-viewport-probe" id="app-viewport-probe" aria-hidden="true"></div>
    @include('theme::partials.icons')
    <main id="mskba-app" class="app-shell">@yield('content')</main>
    @stack('scripts')
</body>
</html>
