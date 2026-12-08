@php
    $appearanceTheme = ($appearanceTheme ?? null) ?: app(\App\Presentation\Theming\DesignThemeManager::class)->current();
    $isTelegramMiniApp = session()->get('telegram_mini_app_context') === true;
    $shouldBootstrapTelegramAuth = ($telegramAuthBootstrap ?? false) === true;
@endphp
<!DOCTYPE html>
<html lang="{{ config('seo.html_lang', 'ru') }}" data-design-theme="{{ $appearanceTheme->slug }}" data-appearance-mode="{{ $appearanceTheme->mode }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
        <meta name="theme-color" content="{{ $appearanceTheme->colors['bg'] }}">
        <meta name="csrf-token" content="{{ csrf_token() }}">
        <meta name="mskba-authenticated" content="{{ auth()->check() ? '1' : '0' }}">
        {{-- The Reverb app key is public; secrets never enter the HTML. --}}
        <meta name="mskba-reverb-app-key" content="{{ config('broadcasting.connections.reverb.key') }}">
        @include('partials.seo.app-head')
        @stack('meta')
        @include('partials.branding.favicon')
        @vite(['resources/themes/mskba_app/css/app.css', 'resources/themes/mskba_app/js/app.js'])
        <link id="mskba-appearance-css" rel="stylesheet" href="{{ app(\App\Presentation\Theming\DesignThemeManager::class)->cssUrl($appearanceTheme) }}">
        @if ($themeScript = app(\App\Presentation\Theming\DesignThemeManager::class)->jsUrl($appearanceTheme))
            <script defer src="{{ $themeScript }}"></script>
        @endif
        @if($isTelegramMiniApp)
            <script async src="https://telegram.org/js/telegram-web-app.js" data-telegram-sdk></script>
        @endif
        @stack('styles')
    </head>
    <body @if($isTelegramMiniApp) data-telegram-mini-app data-account-url="{{ route('account') }}"
        @if($shouldBootstrapTelegramAuth) data-telegram-auth-bootstrap data-telegram-auth-url="{{ route('integrations.telegram.auth') }}"
            data-telegram-auth-fallback="{{ route('welcome', [], false) }}" @endif
        @endif>
        @if($shouldBootstrapTelegramAuth)
            <section class="container panel" data-telegram-bootstrap-screen role="status" aria-live="polite">
                <strong>Открываем MSKBA</strong>
                <p data-telegram-bootstrap-status>Проверяем данные Telegram…</p>
                <a class="button secondary" href="{{ route('welcome') }}">Перейти на сайт</a>
            </section>
        @endif
        @if(in_array(strtolower(request()->getHost()), array_map('strtolower', (array) config('seo.indexable_hosts', ['mskba.ru'])), true))
            @include('partials.analytics.yandex-metrika-noscript')
        @endif
        @include('theme::partials.icons')
        @include('theme::partials.header')
        @include('theme::partials.context-bar')
        {{-- Unified FAQ dialog is available on every page, including the clean homepage. --}}
        @include('theme::partials.context-action-dialogs')
        <main id="mskba-app" class="app-shell">
            @yield('content')
        </main>
        @include('theme::partials.footer')
        @include('theme::partials.mobile-primary-bar')
        @include('theme::partials.help-launcher')
        @include('partials.privacy.cookie-banner')
        @auth
            <section class="app-message-toast-region" data-message-toast-region hidden
                     role="region" aria-label="Непрочитанные сообщения"></section>
        @endauth
        @include('theme::partials.auth-dialog-root')
        @auth
            @unless (request()->routeIs('account.contacts'))
                <div class="app-subscription-contact-dialog">
                    @include('theme::pages.account.partials.contact-add-dialog', [
                        'contactDialogOnly' => true,
                        'telegramBotUsername' => ltrim(trim((string) config('telegram.bot_username')), '@'),
                        'vkEnabled' => trim((string) config('vk.app_id')) !== '',
                        'contactEmulationEnabled' => \App\Modules\Contact\Presentation\Http\Controllers\EmulateSocialContactController::enabled(),
                    ])
                </div>
            @endunless
        @endauth
        @auth
            @if (app(\App\Modules\Identity\Application\Services\PersonalDataDistributionConsentService::class)->requiresSetup(auth()->user()))
                <div data-onboarding-pending
                     data-onboarding-url="{{ route('account.privacy.distribution') }}"
                     data-onboarding-save="{{ route('account.privacy.distribution.update') }}"
                     data-account-url="{{ route('account') }}"
                     data-logout-url="{{ route('auth.logout') }}"
                     data-auto-show="{{ (request()->is('account', 'account/*') && ! request()->routeIs('account.privacy.distribution')) ? '1' : '0' }}"
                     data-force-show="{{ (session()->has('onboarding_required') && ! request()->routeIs('account.privacy.distribution')) ? '1' : '0' }}">
                </div>
            @endif
        @endauth
        @stack('scripts')
        @include('components.favorite-action-dialog')
    </body>
</html>
