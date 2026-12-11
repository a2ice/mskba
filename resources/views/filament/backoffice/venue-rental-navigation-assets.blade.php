@unless(app()->runningUnitTests())
    @vite('resources/js/backoffice-venue-rental-navigation.js')
@endunless
<style>
    [data-venue-rental-nav-anchor] { min-width: 0; }
    .venue-rental-nav.is-fixed {
        position: fixed; top: var(--venue-rental-nav-top); left: var(--venue-rental-nav-left);
        width: var(--venue-rental-nav-width); z-index: 20; box-sizing: border-box;
    }
    /* Disabled native buttons still expose their explanatory title. */
    [data-rental-apply][disabled] { pointer-events: auto; cursor: not-allowed; }
    .venue-rental-nav {
        display: flex; align-items: center; gap: .375rem;
        overflow-x: auto; padding: .5rem; border-radius: .75rem;
        background: var(--gray-50, #f9fafb);
        box-shadow: 0 1px 2px rgb(0 0 0 / .08);
    }
    .dark .venue-rental-nav { background: var(--gray-950, #111827); }
    .venue-rental-nav [data-rental-nav-target] { flex: 0 0 auto; white-space: nowrap; }
    .venue-rental-nav [aria-current="location"] { color: var(--primary-600, currentColor); box-shadow: inset 0 -2px currentColor; }
    .dark .venue-rental-nav [aria-current="location"] { color: var(--primary-400, currentColor); }
</style>
