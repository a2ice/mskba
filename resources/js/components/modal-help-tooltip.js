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

export function mountModalHelpTooltip(dialog, trigger, bubble) {
    if (!dialog || !trigger || !bubble) return {hide() {}};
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
        const body = trigger.closest('.mskba-modal__body');
        if (body) {
            const clip = body.getBoundingClientRect();
            if (anchor.bottom <= clip.top || anchor.top >= clip.bottom) { hide(); return; }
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
    trigger.addEventListener('pointerenter', event => { if (hover.matches && event.pointerType !== 'touch') schedule(); });
    trigger.addEventListener('pointerleave', event => { if (hover.matches && event.pointerType !== 'touch' && !trigger.matches(':focus-visible')) hide(); });
    trigger.addEventListener('focus', () => { if (trigger.matches(':focus-visible')) schedule(); });
    trigger.addEventListener('blur', hide);
    trigger.addEventListener('click', () => { if (bubble.hidden) show(); else if (!hover.matches || trigger.matches(':focus-visible')) hide(); });
    dialog.addEventListener('pointerdown', event => { if (!trigger.contains(event.target)) hide(); });
    dialog.addEventListener('keydown', event => {
        if (event.key === 'Escape' && (!bubble.hidden || timer !== null)) {
            event.preventDefault();
            event.stopPropagation();
            hide();
        }
    }, true);
    dialog.addEventListener('cancel', event => {
        if (!bubble.hidden || timer !== null) { event.preventDefault(); hide(); }
    });
    dialog.addEventListener('close', hide);
    dialog.addEventListener('scroll', position, {capture: true, passive: true});
    window.addEventListener('resize', position);
    // Dragging moves the entire dialog, including the absolutely positioned bubble.
    hide();
    return {hide};
}
