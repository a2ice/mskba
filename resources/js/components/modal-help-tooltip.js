// Shared native-dialog help (UI 023 / Modal 1.1). Keep the bubble in the
// dialog top layer but outside the scroll body; no layout reflow.
export function modalHelpPosition(anchor, bubble, bounds) {
    const gap = 12, offset = 8;
    const clamp = (value, max) => Math.max(gap, Math.min(value, Math.max(gap, max)));
    const above = anchor.top - bounds.top - bubble.height - offset;
    const below = anchor.bottom - bounds.top + offset;
    return {
        left: clamp(anchor.left - bounds.left + anchor.width / 2 - bubble.width / 2, bounds.width - bubble.width - gap),
        top: clamp(above >= gap ? above : below, bounds.height - bubble.height - gap),
    };
}

export function mountModalHelpTooltip(dialog, trigger, bubble, {clipSelector = '.mskba-modal__body'} = {}) {
    if (!dialog || !trigger || !bubble) return {hide() {}, destroy() {}};
    const listeners = new AbortController();
    const listen = (element, type, handler, options = {}) => element.addEventListener(type, handler, {...options, signal: listeners.signal});
    dialog.append(bubble);
    let timer = null;
    const hover = window.matchMedia('(hover: hover) and (pointer: fine)');
    const hide = () => {
        clearTimeout(timer);
        timer = null;
        bubble.hidden = true;
        trigger.setAttribute('aria-expanded', 'false');
    };
    const position = () => {
        if (bubble.hidden) return;
        if (!dialog.open || !trigger.getClientRects().length) { hide(); return; }
        const anchor = trigger.getBoundingClientRect();
        const body = trigger.closest(clipSelector);
        if (body) {
            const clip = body.getBoundingClientRect();
            if (anchor.bottom <= clip.top || anchor.top >= clip.bottom || anchor.right <= clip.left || anchor.left >= clip.right) { hide(); return; }
        }
        const rect = dialog.getBoundingClientRect();
        const bounds = {left: rect.left + dialog.clientLeft, top: rect.top + dialog.clientTop,
            width: dialog.clientWidth, height: dialog.clientHeight};
        const {left, top} = modalHelpPosition(anchor, bubble.getBoundingClientRect(), bounds);
        bubble.style.left = left + 'px';
        bubble.style.top = top + 'px';
    };
    const show = () => {
        clearTimeout(timer);
        timer = null;
        if (!dialog.open || !trigger.getClientRects().length) return;
        bubble.hidden = false;
        trigger.setAttribute('aria-expanded', 'true');
        position();
    };
    const schedule = () => {
        clearTimeout(timer);
        timer = setTimeout(show, 200);
    };
    listen(trigger, 'pointerenter', event => { if (hover.matches && event.pointerType !== 'touch') schedule(); });
    listen(trigger, 'pointerleave', event => { if (hover.matches && event.pointerType !== 'touch' && !trigger.matches(':focus-visible')) hide(); });
    listen(trigger, 'focus', () => { if (trigger.matches(':focus-visible')) schedule(); });
    listen(trigger, 'blur', hide);
    listen(trigger, 'click', () => { if (bubble.hidden) show(); else if (!hover.matches || trigger.matches(':focus-visible')) hide(); });
    listen(dialog, 'pointerdown', event => { if (!trigger.contains(event.target)) hide(); });
    listen(dialog, 'keydown', event => {
        if (event.key === 'Escape' && (!bubble.hidden || timer !== null)) {
            event.preventDefault();
            event.stopPropagation();
            hide();
        }
    }, {capture: true});
    listen(dialog, 'cancel', event => {
        if (!bubble.hidden || timer !== null) { event.preventDefault(); hide(); }
    });
    listen(dialog, 'close', hide);
    listen(dialog, 'scroll', position, {capture: true, passive: true});
    listen(window, 'resize', position);
    // Dragging moves the entire dialog, including the absolutely positioned bubble.
    hide();
    return {hide, destroy() { hide(); listeners.abort(); bubble.remove(); }};
}
