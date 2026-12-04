// Shared UI controller. Studio injects a fixture adapter; catalogs inject GET transport.
export function mountActiveFilters(root, { apply, delay = 1000, count = null }) {
    const scroll = root.querySelector('[data-active-filter-scroll]');
    const status = root.querySelector('[data-active-filter-announcement]');
    const pending = new Set();
    let deadline = 0, timeout = null, frame = null, busy = false;
    const chips = () => [...scroll.querySelectorAll('[data-active-filter-key]')];
    const updateOverflow = () => scroll.toggleAttribute('data-overflow', scroll.scrollLeft + scroll.clientWidth < scroll.scrollWidth - 2);
    const stopClock = () => {
        clearTimeout(timeout);
        cancelAnimationFrame(frame);
        timeout = frame = null;
        root.style.setProperty('--filter-progress', '0%');
    };
    const sync = () => {
        for (const chip of chips()) {
            const marked = pending.has(chip.dataset.activeFilterKey);
            chip.toggleAttribute('data-pending', marked);
            const link = chip.querySelector('[data-active-filter-remove]');
            const label = (marked ? 'Отменить снятие: ' : 'Снять фильтр: ') + link.dataset.label;
            link.setAttribute('aria-label', label);
            link.title = label;
            chip.querySelector('[data-active-filter-timer]').hidden = !marked;
            if (busy) link.setAttribute('aria-disabled', 'true'); else link.removeAttribute('aria-disabled');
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
        root.style.setProperty('--filter-progress', '100%');
        sync();
        const keys = [...pending];
        try {
            const result = await apply(keys);
            if (!result || typeof result.count !== 'string') throw new Error('Invalid result');
            const previousFocus = document.activeElement?.closest('[data-active-filter-key]');
            const restoreFocus = previousFocus && scroll.contains(previousFocus);
            const focusKey = previousFocus?.dataset.activeFilterKey;
            if (result.filters) {
                const offset = scroll.scrollLeft;
                scroll.replaceChildren(...result.filters.querySelector('[data-active-filter-scroll]').children);
                root.dataset.activeFilterSourceUrl = result.filters.dataset.activeFilterSourceUrl;
                scroll.scrollLeft = offset;
            } else {
                chips().filter(chip => keys.includes(chip.dataset.activeFilterKey)).forEach(chip => chip.remove());
            }
            if (count) count.textContent = result.count;
            announce('Фильтры обновлены');
            if (restoreFocus) (chips().find(chip => chip.dataset.activeFilterKey === focusKey)?.querySelector('[data-active-filter-remove]') || scroll.querySelector('[data-active-filter-remove]') || root.closest('.app-active-filter-toolbar')?.querySelector('input[type=search]') || scroll).focus({preventScroll:true});
        } catch {
            announce('Не удалось обновить фильтры. Попробуйте ещё раз.', true);
        } finally {
            pending.clear();
            busy = false;
            root.removeAttribute('data-busy');
            root.removeAttribute('aria-busy');
            stopClock();
            sync();
            root.toggleAttribute('data-empty', chips().length === 0);
            updateOverflow();
            root.dispatchEvent(new CustomEvent('mskba:active-filters-settled', {bubbles:true}));
        }
    }
    function restartClock() {
        stopClock();
        if (!pending.size || busy) return;
        deadline = performance.now() + delay;
        const tick = now => {
            const progress = Math.max(0, Math.min(1, 1 - (deadline - now) / delay));
            root.style.setProperty('--filter-progress', (progress * 100) + '%');
            if (progress < 1) frame = requestAnimationFrame(tick);
        };
        frame = requestAnimationFrame(tick);
        timeout = setTimeout(flush, delay);
    }
    scroll.addEventListener('click', event => {
        const chip = event.target.closest('[data-active-filter-key]');
        if (!chip || !scroll.contains(chip)) return;
        const link = event.target.closest('[data-active-filter-remove]');
        const key = chip.dataset.activeFilterKey;
        const marked = pending.has(key);
        if (!link && !marked) return;
        if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        event.preventDefault();
        if (busy) return;
        announce('');
        if (marked) pending.delete(key); else pending.add(key);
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
