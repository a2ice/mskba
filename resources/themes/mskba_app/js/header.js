// Small progressive enhancement for native <details> navigation.
// Keep independent of the legacy theme's DOM handlers and the future Vue bootstrap.
const controller = new AbortController();
const { signal } = controller;

function closeMenus(except = null) {
    document.querySelectorAll('[data-app-header] details[open]').forEach((menu) => {
        if (menu !== except && !menu.contains(except)) menu.open = false;
    });
}

document.addEventListener('pointerdown', (event) => {
    if (!event.target.closest('[data-app-header]')) closeMenus();
}, { signal });

document.addEventListener('keydown', (event) => {
    if (event.key !== 'Escape') return;
    const opened = [...document.querySelectorAll('[data-app-header] details[open]')];
    if (!opened.length) return;
    const last = opened.at(-1);
    last.open = false;
    last.querySelector('summary')?.focus();
}, { signal });

document.querySelectorAll('[data-app-header] a').forEach((link) => {
    link.addEventListener('click', () => closeMenus(), { signal });
});

// Only one first-level dropdown should be open at a time.
document.querySelectorAll('.app-header-nav-group').forEach((menu) => {
    menu.addEventListener('toggle', () => {
        if (!menu.open) return;
        document.querySelectorAll('.app-header-nav-group[open]').forEach((other) => {
            if (other !== menu) other.open = false;
        });
    }, { signal });
});

if (import.meta.hot) import.meta.hot.dispose(() => controller.abort());


/* Both rows move naturally until the context bar reaches the viewport top.
 * Publish the actual visible boundary for every downstream sticky consumer. */
const siteHeader = document.querySelector('[data-app-header]');
if (siteHeader) {
    const contextBar = document.querySelector('[data-app-context-bar]');
    let safeTop = 0;
    let headerHeight = 0;
    let contextHeight = 0;
    let previousState = '';
    let scrollFrame = null;

    const updateVisibility = () => {
        const visibleHeight = Math.max(0, Math.min(headerHeight, Math.ceil(siteHeader.getBoundingClientRect().bottom - safeTop)));
        const stickyOffset = safeTop + visibleHeight + contextHeight;
        const state = `${safeTop}:${visibleHeight}:${contextHeight}`;
        if (state === previousState) return;
        previousState = state;
        const root = document.documentElement;
        root.style.setProperty('--app-visible-header-height', `${visibleHeight}px`);
        root.style.setProperty('--app-sticky-offset', `${stickyOffset}px`);
        window.dispatchEvent(new CustomEvent('mskba:header-visibility', {
            detail: { visible: visibleHeight > 0, stickyOffset, headerHeight, contextHeight },
        }));
    };
    const updateDimensions = () => {
        safeTop = Math.max(0, Number.parseFloat(window.getComputedStyle?.(document.body)?.paddingTop) || 0);
        headerHeight = Math.ceil(siteHeader.offsetHeight);
        contextHeight = Math.ceil(contextBar?.offsetHeight || 0);
        updateVisibility();
    };
    window.addEventListener('scroll', () => {
        if (scrollFrame !== null) return;
        scrollFrame = window.requestAnimationFrame(() => {
            scrollFrame = null;
            updateVisibility();
        });
    }, { passive: true, signal });
    window.addEventListener('resize', updateDimensions, { passive: true, signal });
    window.addEventListener('mskba:viewport-change', updateDimensions, { signal });
    if ('ResizeObserver' in window) {
        const observer = new ResizeObserver(updateDimensions);
        observer.observe(siteHeader);
        if (contextBar) observer.observe(contextBar);
        signal.addEventListener('abort', () => observer.disconnect(), { once: true });
    }
    updateDimensions();
}
