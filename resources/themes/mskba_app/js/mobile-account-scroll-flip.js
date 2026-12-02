// Only actual document displacement moves the coin. Time is used solely for idle settling.
export const SCROLL_IDLE_MS = 1000;
export const ROTATION_DEG_PER_PX = .18;

export function nextProfileAngle(angle) {
    return 180 + Math.round((angle - 180) / 360) * 360;
}

export function createAccountRotation(initialAngle = 180) {
    let angle = initialAngle;
    let lastScroll = 0;
    let mode = 'idle';
    let settleStart = 0;
    let settleFrom = 0;
    let settleTo = 0;
    let settleDuration = 0;

    function scroll(delta, now) {
        if (!Number.isFinite(delta) || !delta) return angle;
        angle += delta * ROTATION_DEG_PER_PX;
        lastScroll = now;
        mode = 'waiting';
        return angle;
    }

    function step(now) {
        if (mode === 'waiting' && now - lastScroll >= SCROLL_IDLE_MS) {
            settleFrom = angle;
            settleTo = nextProfileAngle(angle);
            if (Math.abs(settleTo - angle) < .001) {
                angle = 180;
                mode = 'idle';
            } else {
                settleStart = now;
                settleDuration = Math.max(180, Math.min(450, Math.abs(settleTo - angle) / .4));
                mode = 'settle';
            }
        }
        if (mode === 'settle') {
            const t = Math.max(0, Math.min(1, (now - settleStart) / settleDuration));
            const eased = 1 - (1 - t) ** 2;
            angle = settleFrom + (settleTo - settleFrom) * eased;
            if (t === 1) {
                angle = 180;
                mode = 'idle';
            }
        }
        return { angle, running: mode === 'settle', mode };
    }
    return { scroll, step };
}

// Safari may report negative / over-max offsets during elastic overscroll.
// Clamp before comparing so rubber-band motion alone never rotates the dock.
export function documentScrollPosition(doc, host) {
    const root = doc.scrollingElement || doc.documentElement;
    const max = Math.max(0, root.scrollHeight - root.clientHeight);
    return Math.max(0, Math.min(max, host.scrollY || 0));
}

function visibleAngle(element, host) {
    const transform = host.getComputedStyle(element).transform;
    try {
        const matrix = new host.DOMMatrixReadOnly(transform === 'none' ? undefined : transform);
        return Math.atan2(-matrix.m13, matrix.m11) * 180 / Math.PI;
    } catch {
        // Older engines still support matrix3d even without DOMMatrixReadOnly.
        const match = transform.match(/^matrix3d\(([^)]+)\)$/);
        if (match) {
            const values = match[1].split(',').map(Number);
            return Math.atan2(-values[2], values[0]) * 180 / Math.PI;
        }
        return 180;
    }
}

export function initMobileAccountScrollFlip(doc = document, host = window) {
    const face = doc.querySelector('.app-mobile-primary__account-flip');
    if (!face) return null;
    const motion = host.matchMedia('(max-width: 768px) and (prefers-reduced-motion: no-preference)');
    let previous = documentScrollPosition(doc, host);
    let frame = null;
    let idleTimer = null;
    let rotation = null;
    const render = angle => face.style.setProperty('--app-mobile-account-angle', angle + 'deg');

    function cancelPending() {
        if (frame !== null) host.cancelAnimationFrame(frame);
        if (idleTimer !== null) host.clearTimeout(idleTimer);
        frame = null;
        idleTimer = null;
    }

    function reset() {
        cancelPending();
        rotation = null;
        if (face.hasAttribute('data-account-scroll-rotation')) render(180);
        previous = documentScrollPosition(doc, host);
    }

    function tick(now) {
        frame = null;
        if (!motion.matches || doc.hidden || !rotation) { reset(); return; }
        const state = rotation.step(now);
        render(state.angle);
        if (state.running) frame = host.requestAnimationFrame(tick);
        else if (state.mode === 'waiting') {
            // A timer can wake early; never begin settling before the full pause.
            idleTimer = host.setTimeout(startSettling, 16);
        }
    }

    function startSettling() {
        idleTimer = null;
        tick(host.performance.now());
    }

    function onScroll() {
        const current = documentScrollPosition(doc, host);
        const delta = current - previous;
        previous = current;
        if (!motion.matches || doc.hidden || !delta) return;
        if (doc.body.classList.contains('app-mobile-primary-open') || doc.querySelector('dialog[open]')) return;
        if (!rotation) {
            const angle = visibleAngle(face, host);
            render(angle);
            face.setAttribute('data-account-scroll-rotation', '');
            rotation = createAccountRotation(angle);
        }
        // Interrupt a settle from the last rendered angle; no autonomous spin or RAF during scroll.
        cancelPending();
        render(rotation.scroll(delta, host.performance.now()));
        idleTimer = host.setTimeout(startSettling, SCROLL_IDLE_MS);
    }

    host.addEventListener('scroll', onScroll, { passive: true });
    host.addEventListener('resize', () => { previous = documentScrollPosition(doc, host); });
    motion.addEventListener?.('change', reset);
    doc.addEventListener('visibilitychange', reset);
    host.addEventListener('pagehide', reset);
    host.addEventListener('pageshow', event => { if (event.persisted) reset(); });
    return { reset };
}
if (typeof document !== 'undefined' && typeof window !== 'undefined') initMobileAccountScrollFlip();
