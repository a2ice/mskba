// Shared activation line: one quarter of the unobstructed content viewport.
export function sectionActivationLine(top, bottom, fraction = 0.25) {
    const start = Math.max(0, top);
    return start + Math.max(0, bottom - start) * fraction;
}

export function visibleContentBottom(win, doc, footer = null) {
    let bottom = win.innerHeight;
    if (win.visualViewport) bottom = Math.min(bottom, win.visualViewport.offsetTop + win.visualViewport.height);
    const candidates = [footer, ...Array.from(doc.querySelectorAll?.('.app-mobile-primary, .mobile-primary-bar__stats, .mobile-primary-bar__actions') ?? [])];
    for (const element of candidates) {
        if (!element || element.hidden || element.getClientRects?.().length === 0) continue;
        const rect = element.getBoundingClientRect();
        // Ignore bars not currently intersecting the usable viewport.
        if (rect.height > 0 && rect.bottom > 0 && rect.top < bottom) bottom = Math.max(0, rect.top);
    }
    return bottom;
}

export function activeSectionAt(sections, line, atEnd = false) {
    const visible = sections.filter(section => section && !section.hidden && section.getClientRects?.().length !== 0);
    if (!visible.length) return null;
    if (atEnd) return visible.at(-1);
    let active = visible[0];
    for (const section of visible) {
        if (section.getBoundingClientRect().top <= line) active = section;
    }
    return active;
}

export function isDocumentEnd(win, doc) {
    const scroller = doc.scrollingElement;
    return Boolean(scroller && scroller.scrollHeight > scroller.clientHeight &&
        scroller.scrollHeight - scroller.clientHeight - scroller.scrollTop <= 2);
}
