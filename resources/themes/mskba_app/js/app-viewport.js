// Presentation only. Telegram identity is established exclusively on the server.
export function isTelegramMiniApp(webApp) {
    return Boolean(webApp && (webApp.initData || (webApp.platform && webApp.platform !== 'unknown')));
}

export function legacyTelegramTop(webApp) {
    if (!isTelegramMiniApp(webApp) || !['ios', 'android', 'android_x'].includes(webApp.platform)) return 0;
    const supportsInsets = (typeof webApp.isVersionAtLeast !== 'function' || webApp.isVersionAtLeast('8.0'))
        && webApp.safeAreaInset && webApp.contentSafeAreaInset;
    return supportsInsets ? 0 : 80;
}

export function initializeAppViewport(doc = document, host = window) {
    const root = doc.documentElement;
    const body = doc.body;
    if (!body?.hasAttribute('data-mskba-app-layout')) return;
    let bound = null;
    const update = () => {
        const telegram = host.Telegram?.WebApp;
        const mini = isTelegramMiniApp(telegram);
        root.dataset.appViewport = mini ? 'telegram-mini-app' : 'browser';
        root.style.setProperty('--app-telegram-legacy-top', legacyTelegramTop(telegram) + 'px');
        const stableHeight = Number(telegram?.viewportStableHeight);
        root.style.setProperty('--app-telegram-stable-height', mini && Number.isFinite(stableHeight) && stableHeight > 0 ? stableHeight + 'px' : '100dvh');
        for (const [prefix, inset] of [['safe', telegram?.safeAreaInset], ['content', telegram?.contentSafeAreaInset]]) {
            for (const side of ['top', 'right', 'bottom', 'left']) {
                const value = Number(inset?.[side]);
                root.style.setProperty('--app-telegram-' + prefix + '-' + side,
                    mini && Number.isFinite(value) && value >= 0 ? value + 'px' : '0px');
            }
        }
        host.dispatchEvent(new CustomEvent('mskba:viewport-change'));
    };
    const bind = () => {
        const telegram = host.Telegram?.WebApp;
        if (isTelegramMiniApp(telegram) && telegram !== bound) {
            bound = telegram;
            for (const event of ['safeAreaChanged', 'contentSafeAreaChanged', 'fullscreenChanged', 'viewportChanged']) {
                try { telegram.onEvent?.(event, update); } catch { /* Older clients. */ }
            }
            try { telegram.ready?.(); telegram.expand?.(); } catch { /* Browser fallback. */ }
        }
        update();
    };
    doc.querySelector('[data-telegram-sdk]')?.addEventListener('load', bind, { once: true });
    host.addEventListener('resize', update, { passive: true });
    host.addEventListener('pageshow', bind);
    bind();
}

if (typeof document !== 'undefined') initializeAppViewport();
