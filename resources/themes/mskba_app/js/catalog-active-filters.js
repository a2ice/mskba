// Candidate: the transport belongs to the caller. Studio uses only a local fixture adapter.
export function mountActiveFilters(root, { apply, delay = 1500 }) {
    const scroll = root.querySelector('[data-active-filter-scroll]');
    const timer = root.querySelector('[data-active-filter-timer]');
    const count = root.querySelector('[data-active-filter-count]');
    const status = root.querySelector('[data-active-filter-announcement]');
    const pending = new Set();
    let deadline = 0, timeout = null, frame = null, busy = false;
    const chips = () => [...scroll.querySelectorAll('[data-active-filter-key]')];
    const updateOverflow = () => scroll.toggleAttribute('data-overflow', scroll.scrollLeft + scroll.clientWidth < scroll.scrollWidth - 2);
    const stopClock = () => {
        clearTimeout(timeout);
        cancelAnimationFrame(frame);
        timeout = frame = null;
        timer.hidden = true;
        timer.style.setProperty('--filter-progress', '0%');
    };
    const sync = () => {
        for (const chip of chips()) {
            const marked = pending.has(chip.dataset.activeFilterKey);
            chip.toggleAttribute('data-pending', marked);
            const link = chip.querySelector('[data-active-filter-remove]');
            const label = (marked ? 'Отменить снятие: ' : 'Снять фильтр: ') + link.dataset.label;
            link.setAttribute('aria-label', label);
            link.title = label;
        }
    };
    const announce = (message, error = false) => {
        status.textContent = message;
        status.toggleAttribute('data-error', error);
    };
    async function flush() {
        if (busy || !pending.size) return;
        stopClock();
        busy = true;
        root.setAttribute('data-busy', '');
        root.setAttribute('aria-busy', 'true');
        timer.hidden = false;
        timer.style.setProperty('--filter-progress', '100%');
        const keys = [...pending];
        try {
            const result = await apply(keys);
            if (!result || typeof result.count !== 'string') throw new Error('Invalid result');
            const removed = chips().filter(chip => keys.includes(chip.dataset.activeFilterKey));
            const restoreFocus = removed.some(chip => chip.contains(document.activeElement));
            removed.forEach(chip => chip.remove());
            count.textContent = result.count;
            announce('Фильтры обновлены');
            if (restoreFocus) (scroll.querySelector('[data-active-filter-remove]') || scroll).focus({preventScroll:true});
        } catch {
            announce('Не удалось обновить фильтры. Попробуйте ещё раз.', true);
        } finally {
            pending.clear();
            busy = false;
            root.removeAttribute('data-busy');
            root.removeAttribute('aria-busy');
            stopClock();
            sync();
            updateOverflow();
        }
    }
    function restartClock() {
        stopClock();
        if (!pending.size || busy) return;
        deadline = performance.now() + delay;
        timer.hidden = false;
        const tick = now => {
            const progress = Math.max(0, Math.min(1, 1 - (deadline - now) / delay));
            timer.style.setProperty('--filter-progress', (progress * 100) + '%');
            if (progress < 1) frame = requestAnimationFrame(tick);
        };
        frame = requestAnimationFrame(tick);
        timeout = setTimeout(flush, delay);
    }
    scroll.addEventListener('click', event => {
        const link = event.target.closest('[data-active-filter-remove]');
        if (!link || !scroll.contains(link)) return;
        if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        event.preventDefault();
        if (busy) return;
        announce('');
        const key = link.closest('[data-active-filter-key]').dataset.activeFilterKey;
        if (pending.has(key)) pending.delete(key); else pending.add(key);
        sync();
        if (!pending.size) stopClock();
        else if (chips().length === 1) void flush();
        else restartClock();
    });
    let lastScroll = scroll.scrollLeft;
    scroll.addEventListener('scroll', () => {
        updateOverflow();
        if (scroll.scrollLeft !== lastScroll && pending.size && !busy) restartClock();
        lastScroll = scroll.scrollLeft;
    }, {passive:true});
    if ('ResizeObserver' in window) new ResizeObserver(updateOverflow).observe(scroll);
    updateOverflow();
}
