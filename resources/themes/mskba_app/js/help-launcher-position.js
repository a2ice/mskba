// Only FAQ can be moved; the venue-create CTA and global footer anchor are untouched.
const positionKey = 'mskba:help-position:v1';
export function clampHelpPosition(left, top, size, width, height) {
    const outside = size * .45;
    return {
        left: Math.max(-outside, Math.min(width - size + outside, left)),
        top: Math.max(-outside, Math.min(height - size + outside, top)),
    };
}
export function initHelpPosition(doc = document, host = window) {
    const launcher = doc.querySelector('[data-help-launcher]');
    let saved = null;
    try {
        const value = JSON.parse(host.localStorage.getItem(positionKey));
        if (value && Number.isFinite(value.x) && Number.isFinite(value.y)) saved = value;
    } catch { /* Storage is optional. */ }
    const size = () => parseFloat(host.getComputedStyle(launcher).getPropertyValue('--app-help-size')) || 50;
    function place(left, top) {
        const p = clampHelpPosition(left, top, size(), host.innerWidth, host.innerHeight);
        launcher.setAttribute('data-help-positioned', '');
        launcher.dispatchEvent(new Event('mskba:help-positioned'));
        Object.assign(launcher.style, { left: p.left + 'px', top: p.top + 'px', right: 'auto', bottom: 'auto' });
        return p;
    }
    function restore() {
        if (launcher && saved) place(saved.x * host.innerWidth, saved.y * host.innerHeight);
    }
    function reset() {
        saved = null;
        try { host.localStorage.removeItem(positionKey); } catch { /* Storage is optional. */ }
        if (launcher) {
            launcher.removeAttribute('data-help-positioned');
            for (const prop of ['left', 'top', 'right', 'bottom']) launcher.style.removeProperty(prop);
        }
    }
    doc.querySelectorAll('[data-help-position-reset]').forEach(button => button.addEventListener('click', () => {
        reset();
        const status = doc.querySelector('[data-help-position-status]');
        if (status) status.textContent = 'Расположение сброшено.';
    }));
    if (!launcher) return;
    restore();
    host.addEventListener('resize', restore);
    let drag = null;
    let suppress = false;
    launcher.addEventListener('pointerdown', event => {
        if (!event.isPrimary || event.button !== 0) return;
        suppress = false;
        launcher.dispatchEvent(new Event('mskba:help-positioned'));
        const rect = launcher.getBoundingClientRect();
        drag = { id: event.pointerId, x: event.clientX, y: event.clientY, left: rect.right - size(), top: rect.top, moved: false };
        launcher.setPointerCapture(event.pointerId);
    });
    launcher.addEventListener('pointermove', event => {
        if (!drag || drag.id !== event.pointerId) return;
        const dx = event.clientX - drag.x, dy = event.clientY - drag.y;
        if (!drag.moved && Math.hypot(dx, dy) < 6) return;
        drag.moved = true;
        const p = place(drag.left + dx, drag.top + dy);
        saved = { x: p.left / host.innerWidth, y: p.top / host.innerHeight };
    });
    function finish(event) {
        if (!drag || drag.id !== event.pointerId) return;
        suppress = drag.moved;
        if (drag.moved && saved) {
            try { host.localStorage.setItem(positionKey, JSON.stringify(saved)); } catch { /* Storage is optional. */ }
        }
        drag = null;
    }
    launcher.addEventListener('pointerup', finish);
    launcher.addEventListener('pointercancel', finish);
    launcher.addEventListener('lostpointercapture', finish);
    launcher.addEventListener('click', event => {
        if (suppress && event.detail !== 0) {
            event.preventDefault();
            event.stopImmediatePropagation();
        }
        suppress = false;
    }, true);
}
if (typeof document !== 'undefined') initHelpPosition();
