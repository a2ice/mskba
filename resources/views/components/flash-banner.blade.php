@props(['message' => session('status')])

@if(filled($message))
    <div {{ $attributes->class(['mskba-flash-banner']) }} data-flash-banner>
        <p class="mskba-flash-banner__message" role="status">{{ $message }}</p>
        <button type="button" class="mskba-flash-banner__dismiss" data-flash-banner-dismiss aria-label="Закрыть уведомление">
            <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true" focusable="false"><path d="m6 6 12 12M18 6 6 18"/></svg>
        </button>
    </div>
@endif
