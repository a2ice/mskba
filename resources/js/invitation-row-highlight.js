// The anchor locates the record; highlight is transient interaction state.
export function initInvitationRowHighlight(root, lists) {
    const rowSelector = '.participation-management__record[id^="sent-invitation-"]';
    const highlightedClass = 'is-invitation-highlighted';
    const validHash = hash => /^#sent-invitation-\d+$/.test(hash);
    let activeId = validHash(location.hash) ? location.hash.slice(1) : null;
    let wasVisible = false;

    const rowFor = node => node?.closest?.(rowSelector);
    const activeRow = () => activeId ? lists.querySelector('#'+activeId) : null;
    const sync = () => {
        for (const row of lists.querySelectorAll(rowSelector)) {
            row.classList.toggle(highlightedClass, row.id === activeId);
            if (row.id === activeId) {
                const rect = row.getBoundingClientRect();
                if (rect.bottom > 0 && rect.top < window.innerHeight) wasVisible = true;
            }
        }
    };
    const clear = () => {
        activeId = null;
        wasVisible = false;
        sync();
    };
    const onHashChange = () => {
        activeId = validHash(location.hash) ? location.hash.slice(1) : null;
        wasVisible = false;
        sync();
    };
    const onClick = event => {
        const link = event.target.closest?.('a[href]');
        if (!link || event.defaultPrevented || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || event.button > 0) return;
        const url = new URL(link.href, location.href);
        if (url.origin !== location.origin || url.pathname !== location.pathname || url.search !== location.search || !validHash(url.hash)) return;
        if (!lists.querySelector(url.hash)) return;
        // A repeated click on the same fragment does not emit hashchange.
        activeId = url.hash.slice(1);
        wasVisible = false;
        sync();
    };
    const onPointerOut = event => {
        const row = rowFor(event.target);
        if (row?.id === activeId && !row.contains(event.relatedTarget)) clear();
    };
    const onPointerDown = event => {
        if (event.pointerType === 'touch' && activeId && rowFor(event.target)?.id !== activeId) clear();
    };
    const onTouchLeave = event => {
        if (event.pointerType === 'touch' && rowFor(event.target)?.id === activeId) clear();
    };
    const onScroll = () => {
        if (!window.matchMedia('(any-pointer: coarse)').matches) return;
        const row = activeRow();
        if (!row) return;
        const rect = row.getBoundingClientRect();
        if (rect.bottom > 0 && rect.top < window.innerHeight) wasVisible = true;
        else if (wasVisible) clear();
    };
    // A cross-page anchor can arrive before history is refreshed. Keep its ID
    // in memory, but do not re-read the hash when Reverb replaces the list.
    root.addEventListener('click', onClick);
    lists.addEventListener('pointerout', onPointerOut);
    lists.addEventListener('pointerup', onTouchLeave);
    lists.addEventListener('pointercancel', onTouchLeave);
    document.addEventListener('pointerdown', onPointerDown);
    document.addEventListener('scroll', onScroll, {capture:true, passive:true});
    window.addEventListener('hashchange', onHashChange);
    sync();

    return {
        sync,
        dispose() {
            root.removeEventListener('click', onClick);
            lists.removeEventListener('pointerout', onPointerOut);
            lists.removeEventListener('pointerup', onTouchLeave);
            lists.removeEventListener('pointercancel', onTouchLeave);
            document.removeEventListener('pointerdown', onPointerDown);
            document.removeEventListener('scroll', onScroll, true);
            window.removeEventListener('hashchange', onHashChange);
        },
    };
}
