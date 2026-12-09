<div class="app-header-mobile-account">
    @if($menuAuthenticated)
        <a class="app-header-mobile-link" href="{{ $menuAccountUrl }}"><svg aria-hidden="true"><use href="#user"/></svg> {{ $menuNeedsPrivacySetup ? 'Завершить регистрацию' : 'Личный кабинет' }}</a>
    @else
        <a class="app-header-mobile-link" href="{{ $menuLoginUrl }}" data-auth-trigger><svg aria-hidden="true"><use href="#user"/></svg> Войти в аккаунт</a>
    @endif
</div>
