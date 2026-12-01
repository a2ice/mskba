@extends('theme::layouts.app', ['title' => $title ?? 'Аккаунт', 'breadcrumbs' => $breadcrumbs ?? null])

@section('content')
    <section class="app-account-section" aria-label="Личный кабинет">
        <div class="container app-account-section__inner">
            @if ($isFirstSetup ?? false)
                <div class="app-account-onboarding-content" data-privacy-onboarding-shell>
                    @yield('account-content')
                </div>
            @else
                @hasSection('account-heading')
                    <div class="app-account-section__heading">
                        @yield('account-heading')
                    </div>
                @endif
                <div class="app-account-layout{{ ($compactSidebar ?? false) ? ' app-account-layout--compact-sidebar' : '' }}">
                    <aside class="app-account-layout__aside" aria-label="Навигация аккаунта">
                        @include('theme::partials.account.sidebar')
                    </aside>
                    @push('mobile-context-account')
                        <nav class="app-mobile-primary__account-nav app-account-nav__links" data-context-account-navigation aria-label="Разделы аккаунта">
                            @include('theme::partials.account.nav-items', [
                                'accountItems' => app(\App\Presentation\Navigation\MenuResolver::class)->resolve('account'),
                                'accountNavDepth' => 0,
                            ])
                        </nav>
                    @endpush
                    <div class="app-account-layout__content">
                        @stack('account-intro')
                        @yield('account-content')
                    </div>
                </div>
            @endif
        </div>
    </section>
@endsection
