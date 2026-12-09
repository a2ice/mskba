// Only explicitly marked, transient success messages may be dismissed.
export function bindFlashBannerDismissal(doc = document) {
    if (doc.documentElement.hasAttribute('data-flash-banner-ready')) return;
    doc.documentElement.setAttribute('data-flash-banner-ready', '');
    doc.addEventListener('click', event => {
        const button = event.target?.closest?.('[data-flash-banner-dismiss]');
        if (!button) return;
        const banner = button.closest('[data-flash-banner]');
        if (!banner) return;
        event.preventDefault();
        banner.remove();
    });
}
