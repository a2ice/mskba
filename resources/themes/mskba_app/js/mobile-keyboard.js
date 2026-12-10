// Software keyboard detection is a presentation hint, not a focus policy.
// Remember the unoccluded viewport for browsers that resize both viewports.
export function isKeyboardEditable(element) {
    if (!element || element.disabled || element.readOnly
        || element.getAttribute?.('inputmode') === 'none') return false;
    if (element.isContentEditable) return true;
    const tag = element.tagName?.toLowerCase();
    return tag === 'textarea' || (tag === 'input'
        && ['text', 'search', 'email', 'tel', 'url', 'password', 'number'].includes(element.type || 'text'));
}

export function createKeyboardTracker() {
    let baseline = 0, width = 0, open = false;
    return ({mobile, layoutHeight, layoutWidth, visualHeight, visualTop = 0, scale = 1, editable}) => {
        if (!mobile || !Number.isFinite(visualHeight) || visualHeight <= 0
            || !Number.isFinite(layoutHeight) || layoutHeight <= 0) {
            baseline = 0; width = 0; open = false;
            return {open: false, offset: 0};
        }
        // Pinch zoom is not a keyboard. Do not poison the normal height baseline.
        if (Math.abs(scale - 1) > .05) return {open: false, offset: 0};
        if (width && Math.abs(layoutWidth - width) > 40) {
            baseline = 0; open = false;
        }
        width = layoutWidth;
        const fullHeight = Math.max(layoutHeight, visualHeight);
        if (!open) baseline = Math.max(baseline, fullHeight);
        const loss = Math.max(0, baseline - visualHeight);
        const threshold = Math.max(120, baseline * .18);
        // Hysteresis covers focus transfers and blur before the keyboard closes.
        // On Android both viewports can shrink together, so loss and bottom
        // occlusion are deliberately separate measurements.
        open = open ? loss > 70 : Boolean(editable && loss >= threshold);
        if (!open && !editable) baseline = fullHeight;
        return {open, offset: open ? Math.max(0, Math.round(layoutHeight - visualHeight - visualTop)) : 0};
    };
}
