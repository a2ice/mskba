// Historical entry-point filename retained for the existing app import and CI.
// Scroll changes only the stationary progress ring, never the intro flip.
export function documentScrollProgress(doc, host) {
    const root = doc.scrollingElement || doc.documentElement;
    const max = root.scrollHeight - root.clientHeight;
    if (!Number.isFinite(max) || max <= 0 || root.clientHeight <= 0) return 0;
    const offset = Number.isFinite(host.scrollY) ? host.scrollY : root.scrollTop;
    if (!Number.isFinite(offset)) return 0;
    // Safari elastic overscroll may report offsets outside the document.
    return Math.max(0, Math.min(1, offset / max));
}

export function initMobileAccountScrollProgress(doc = document, host = window) {
    const coin = doc.querySelector('.app-mobile-primary__account-coin');
    if (!coin) return null;
    const mobile = host.matchMedia('(max-width: 768px)');
    let frame = null;
    let last = null;

    function render() {
        frame = null;
        if (!mobile.matches) return;
        const angle = documentScrollProgress(doc, host) * 360;
        if (angle === last) return;
        last = angle;
        coin.style.setProperty('--app-mobile-scroll-progress', angle + 'deg');
    }

    function schedule() {
        if (!mobile.matches || frame !== null) return;
        frame = host.requestAnimationFrame(render);
    }

    host.addEventListener('scroll', schedule, { passive: true });
    host.addEventListener('resize', schedule, { passive: true });
    host.addEventListener('pageshow', schedule);
    mobile.addEventListener?.('change', schedule);
    doc.addEventListener('visibilitychange', schedule);
    // AJAX lists and expandable sections can change the range without scrolling.
    if (typeof host.ResizeObserver === 'function') {
        const observer = new host.ResizeObserver(schedule);
        observer.observe(doc.scrollingElement || doc.documentElement);
        if (doc.body && doc.body !== (doc.scrollingElement || doc.documentElement)) observer.observe(doc.body);
    }
    render();
    return { schedule };
}

if (typeof document !== 'undefined' && typeof window !== 'undefined') initMobileAccountScrollProgress();
