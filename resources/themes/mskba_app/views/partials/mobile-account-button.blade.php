@php
    $dockAvatar = $dockUser?->profile?->avatarUrl();
    $dockNeedsPrivacySetup = $dockUser !== null
        && app(\App\Modules\Identity\Application\Services\PersonalDataDistributionConsentService::class)->requiresSetup($dockUser);
@endphp
<a class="app-mobile-primary__action app-mobile-primary__action--home"
   href="{{ $dockUser ? route($dockNeedsPrivacySetup ? 'account.privacy.distribution' : 'account') : route('login') }}"
   aria-label="{{ $dockUser ? 'Личный кабинет' : 'Войти в аккаунт' }}"
   @if(!$dockUser) data-auth-trigger data-auth-redirect="{{ route('account') }}" @endif
   data-mobile-account-url="{{ route('account') }}"
   @if(request()->routeIs('account')) aria-current="page" @endif>
    <span class="app-mobile-primary__account-coin" aria-hidden="true">
        <span class="app-mobile-primary__account-flip">
            <span class="app-mobile-primary__home-mark"></span>
            <span class="app-mobile-primary__account-face">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><use href="#user"/></svg>
                @if($dockAvatar)
                    <img data-mobile-account-avatar src="{{ $dockAvatar }}" alt="">
                @endif
            </span>
        </span>
    </span>
</a>
