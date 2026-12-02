// The dock is fixed; only document scrolling drives the existing two-sided circle.
export const SCROLL_IDLE_MS = 1000;
export const ROTATION_DEG_PER_MS = .18;

export function nextProfileAngle(angle, direction) {
    const turns = (angle - 180) / 360;
    const nearest = 180 + Math.round(turns) * 360;
    if (Math.abs(nearest - angle) < .001) return nearest;
    return 180 + (direction > 0 ? Math.ceil(turns) : Math.floor(turns)) * 360;
}

export function createAccountRotation(initialAngle = 180) {
    let angle = initialAngle;
    let direction = 1;
    let lastScroll = 0;
    let lastFrame = 0;
    let mode = 'idle';
    let settleStart = 0;
    let settleFrom = 0;
    let settleTo = 0;
    let settleDuration = 0;

    function scroll(nextDirection, now) {
        if (!nextDirection) return;
        // Preserve the currently rendered angle when reversing or resuming.
        direction = nextDirection > 0 ? 1 : -1;
        if (mode !== 'spin') lastFrame = now;
        lastScroll = now;
        mode = 'spin';
    }

    function step(now) {
        if (mode === 'spin') {
            const until = Math.min(now, lastScroll + SCROLL_IDLE_MS);
            const dt = Math.max(0, Math.min(50, until - lastFrame));
            angle += dt * direction * ROTATION_DEG_PER_MS;
            lastFrame = now;
            if (now - lastScroll >= SCROLL_IDLE_MS) {
                settleFrom = angle;
                settleTo = nextProfileAngle(angle, direction);
                if (Math.abs(settleTo - angle) < .001) {
                    angle = 180;
                    mode = 'idle';
                } else {
                    settleStart = now;
                    settleDuration = Math.max(200, Math.min(750, Math.abs(settleTo - angle) / .4));
                    mode = 'settle';
                }
            }
        } else if (mode === 'settle') {
            const t = Math.max(0, Math.min(1, (now - settleStart) / settleDuration));
            const eased = 1 - (1 - t) ** 2;
            angle = settleFrom + (settleTo - settleFrom) * eased;
            if (t === 1) {
                // All profile angles are visually identical; bound the value.
                angle = 180;
                mode = 'idle';
            }
        }
        return { angle, running: mode !== 'idle', mode };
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
    let rotation = null;
    const render = angle => face.style.setProperty('--app-mobile-account-angle', angle + 'deg');

    function reset() {
        if (frame !== null) host.cancelAnimationFrame(frame);
        frame = null;
        rotation = null;
        if (face.hasAttribute('data-account-scroll-rotation')) render(180);
        previous = documentScrollPosition(doc, host);
    }

    function tick(now) {
        frame = null;
        if (!motion.matches || doc.hidden) { reset(); return; }
        const state = rotation.step(now);
        render(state.angle);
        if (state.running) frame = host.requestAnimationFrame(tick);
    }

    function onScroll() {
        const current = documentScrollPosition(doc, host);
        const delta = current - previous;
        previous = current;
        if (!motion.matches || doc.hidden || !delta) return;
        // No listeners on touchmove or nested scroll regions; only viewport scroll.
        // The dock and native dialogs lock the background while open.
        if (doc.body.classList.contains('app-mobile-primary-open') || doc.querySelector('dialog[open]')) return;
        if (!rotation) {
            const angle = visibleAngle(face, host);
            render(angle);
            face.setAttribute('data-account-scroll-rotation', '');
            rotation = createAccountRotation(angle);
        }
        rotation.scroll(Math.sign(delta), host.performance.now());
        if (frame === null) frame = host.requestAnimationFrame(tick);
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
