import './app-viewport.js';
import { createLoadingLayer } from './app-loading-layer.js';

export function readLaunchInitData(host) {
    return host.Telegram?.WebApp?.initData
        || new URLSearchParams(host.location.hash.replace(/^#/, '')).get('tgWebAppData')
        || '';
}

export function sameOriginDestination(value, origin) {
    if (typeof value !== 'string' || !value.startsWith('/') || value.startsWith('//')) return null;
    try {
        const url = new URL(value, origin);
        return url.origin === origin ? url.pathname + url.search + url.hash : null;
    } catch { return null; }
}

export function hasContextualLaunch(initData) {
    const start = new URLSearchParams(initData).get('start_param') || '';
    return /^(event_invite_|invitation_|event_|coordination_|rental_coordination_|content_|notification_)/.test(start);
}

export function canOfferSiteFallback(initData) {
    // This is a UI decision only, never an identity or authorization check.
    // Unknown or contextual launches must retain their original retry path.
    return Boolean(initData && new URLSearchParams(initData).has('auth_date')
        && !new URLSearchParams(initData).get('start_param'));
}

function waitForInitData(host) {
    return new Promise(resolve => {
        const deadline = Date.now() + 3000;
        const check = () => {
            const data = readLaunchInitData(host);
            if (data || Date.now() >= deadline) resolve(data);
            else host.setTimeout(check, 100);
        };
        check();
    });
}

function postAuth(host, url, initData, csrf) {
    return new Promise((resolve, reject) => {
        const xhr = new host.XMLHttpRequest();
        xhr.open('POST', url, true);
        xhr.withCredentials = true;
        xhr.setRequestHeader('Accept', 'application/json');
        xhr.setRequestHeader('Content-Type', 'application/json');
        xhr.setRequestHeader('X-CSRF-TOKEN', csrf);
        xhr.timeout = 15000;
        xhr.onload = () => {
            let response;
            try { response = JSON.parse(xhr.responseText); } catch { /* Invalid response. */ }
            if (xhr.status >= 200 && xhr.status < 300 && response?.status === 'success') resolve(response);
            else reject(new Error(xhr.status === 422 ? 'Не удалось подтвердить данные Telegram. Откройте Mini App заново.'
                : xhr.status === 419 ? 'Сессия истекла. Повторите попытку.'
                : 'Не удалось выполнить вход. Повторите попытку.'));
        };
        xhr.onerror = () => reject(new Error('Не удалось связаться с сервером. Проверьте соединение и повторите попытку.'));
        xhr.ontimeout = () => reject(new Error('Истекло время ожидания авторизации Telegram. Повторите попытку.'));
        xhr.send(JSON.stringify({ init_data: initData }));
    });
}

export async function bootstrapTelegram(doc = document, host = window) {
    const body = doc.body;
    const screen = doc.querySelector('[data-app-loading-layer]');
    if (!screen || !body?.hasAttribute('data-telegram-auth-bootstrap')) return;
    const layer = createLoadingLayer(screen);
    // Reload rather than replaying a stale CSRF token after a timed-out login.
    // Telegram preserves launch parameters in its WebView; the original hash stays intact.
    layer.onRetry(() => host.location.reload());
    let initData = '';
    try {
        layer.show('Проверяем данные Telegram…');
        initData = await waitForInitData(host);
        if (!initData) throw new Error('Не получены данные Telegram. Откройте Mini App заново или повторите попытку.');
        const url = body.dataset.telegramAuthUrl;
        if (!url || new URL(url, host.location.origin).origin !== host.location.origin) throw new Error('Не удалось настроить вход. Повторите попытку.');
        layer.show('Подключаем ваш аккаунт Telegram…');
        const result = await postAuth(host, url, initData, doc.querySelector('meta[name="csrf-token"]')?.content || '');
        const resolvedDestination = sameOriginDestination(result.start_destination, host.location.origin);
        if (!resolvedDestination && hasContextualLaunch(initData)) {
            throw new Error('Не удалось открыть приглашение или целевую страницу. Проверьте ссылку и повторите попытку.');
        }
        const destination = resolvedDestination || sameOriginDestination(body.dataset.telegramAuthFallback, host.location.origin);
        if (!destination) throw new Error('Не удалось открыть страницу. Повторите попытку.');
        body.dataset.telegramAuthState = 'authenticated';
        // Keep the layer visible until the next document commits; no guest-page flash.
        layer.show('Открываем страницу…');
        host.location.replace(destination);
        host.setTimeout(() => {
            // If navigation stalls without replacing this document, keep retry available.
            if (body.dataset.telegramAuthState !== 'authenticated') return;
            body.dataset.telegramAuthState = 'error';
            layer.error('Не удалось загрузить страницу. Повторите попытку.', { allowFallback: canOfferSiteFallback(initData) });
        }, 30000);
    } catch (error) {
        body.dataset.telegramAuthState = 'error';
        layer.error(error?.message || 'Не удалось авторизоваться через Telegram.', { allowFallback: canOfferSiteFallback(initData) });
    }
}
if (typeof document !== 'undefined') bootstrapTelegram();
