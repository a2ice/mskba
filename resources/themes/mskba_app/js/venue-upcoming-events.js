for (const section of document.querySelectorAll('[data-venue-upcoming]')) {
    const rail = section.querySelector('[data-venue-upcoming-rail]');
    const status = section.querySelector('[data-venue-upcoming-status]');
    const marker = rail.querySelector('[data-venue-upcoming-next]');
    const reduced = window.matchMedia('(prefers-reduced-motion: reduce)');
    let next = marker?.dataset.venueUpcomingNext || '';
    let loading = false;
    let visible = false;
    let hovered = false;
    let pausedUntil = 0;
    let retryAfter = 0;
    let openTooltip = null;
    const ids = new Set([...rail.querySelectorAll('[data-venue-upcoming-item]')].map(item => item.dataset.venueUpcomingItem));
    const pause = () => { pausedUntil = Date.now() + 10000; };
    const closeTooltip = () => {
        if (!openTooltip) return;
        const details = openTooltip;
        openTooltip = null;
        const note = details.querySelector('[role="note"]');
        if (typeof note?.hidePopover === 'function' && note.matches(':popover-open')) note.hidePopover();
        if (note) {
            note.removeAttribute('popover');
            note.style.position = 'absolute';
        }
        details.open = false;
    };
    const positionTooltip = details => {
        const note = details.querySelector('[role="note"]');
        const trigger = details.querySelector('summary');
        if (!note || !trigger) return;
        // Top layer escapes overflow clipping without changing the existing
        // tooltip text, trigger, or styling contract.
        if (typeof note.showPopover === 'function') {
            note.setAttribute('popover', 'manual');
            if (!note.matches(':popover-open')) note.showPopover();
        }
        const rect = trigger.getBoundingClientRect();
        const width = Math.min(280, window.innerWidth - 24);
        Object.assign(note.style, { position:'fixed', inset:'auto', margin:'0', width:width+'px',
            left:Math.max(12, Math.min(rect.left, window.innerWidth-width-12))+'px', top:(rect.bottom+6)+'px' });
        if (note.getBoundingClientRect().bottom > window.innerHeight-12) {
            note.style.top = Math.max(12, rect.top-note.offsetHeight-6)+'px';
        }
    };
    rail.addEventListener('toggle', event => {
        const details = event.target;
        if (!(details instanceof HTMLDetailsElement) || !details.matches('[data-event-comment-tooltip]')) return;
        if (details.open) {
            if (openTooltip && openTooltip !== details) closeTooltip();
            openTooltip = details;
            pause();
            positionTooltip(details);
        } else if (openTooltip === details) closeTooltip();
    }, true);
    document.addEventListener('click', event => {
        if (openTooltip && !openTooltip.contains(event.target)) closeTooltip();
    });
    document.addEventListener('keydown', event => {
        if (event.key === 'Escape' && openTooltip) {
            const trigger = openTooltip.querySelector('summary');
            event.preventDefault();
            closeTooltip();
            trigger?.focus();
        }
    });
    window.addEventListener('resize', closeTooltip);
    window.addEventListener('scroll', closeTooltip, { passive:true });
    const loadMore = async () => {
        if (!next || loading || Date.now() < retryAfter) return;
        loading = true;
        status.hidden = true;
        rail.setAttribute('aria-busy','true');
        try {
            const url = new URL(next, location.href);
            if (url.origin !== location.origin) throw new Error('Invalid event page');
            const response = await fetch(url, { credentials:'same-origin', headers:{ 'Accept':'text/html' } });
            if (!response.ok) throw new Error('Unable to load events');
            const template = document.createElement('template');
            template.innerHTML = await response.text();
            const following = template.content.querySelector('[data-venue-upcoming-next]');
            if (!following) throw new Error('Invalid event fragment');
            for (const item of template.content.querySelectorAll('[data-venue-upcoming-item]')) {
                const id = item.dataset.venueUpcomingItem;
                if (ids.has(id)) continue;
                ids.add(id);
                rail.insertBefore(item, marker);
            }
            const followingUrl = following.dataset.venueUpcomingNext || '';
            next = followingUrl === next ? '' : followingUrl;
            marker.dataset.venueUpcomingNext = next;
        } catch {
            status.textContent = 'Не удалось загрузить мероприятия. Прокрути ещё раз.';
            status.hidden = false;
            retryAfter = Date.now()+3000;
        } finally {
            loading = false;
            rail.removeAttribute('aria-busy');
        }
    };
    const nearEnd = () => rail.scrollWidth - rail.clientWidth - rail.scrollLeft < 180;
    rail.addEventListener('scroll', () => {
        closeTooltip();
        if (visible && nearEnd()) void loadMore();
    }, { passive:true });
    rail.addEventListener('pointerenter', () => { hovered = true; });
    rail.addEventListener('pointerleave', () => { hovered = false; });
    rail.addEventListener('pointerdown', pause, { passive:true });
    rail.addEventListener('wheel', pause, { passive:true });
    rail.addEventListener('keydown', event => {
        pause();
        if (event.target !== rail || !['ArrowLeft','ArrowRight'].includes(event.key)) return;
        event.preventDefault();
        rail.scrollBy({left:event.key==='ArrowRight' ? 280 : -280, behavior:reduced.matches?'auto':'smooth'});
    });
    if ('IntersectionObserver' in window) {
        const observer = new IntersectionObserver(entries => {
            visible = entries[0].isIntersecting;
            if (visible && nearEnd()) void loadMore();
        }, { threshold:0.1 });
        observer.observe(rail);
    } else visible = true;
    window.setInterval(() => {
        if (document.hidden || !visible || reduced.matches || hovered || openTooltip || rail.contains(document.activeElement) || Date.now()<pausedUntil) return;
        if (rail.scrollWidth <= rail.clientWidth+2) return;
        const step = (rail.querySelector('[data-venue-upcoming-item]')?.getBoundingClientRect().width || 280)+12;
        if (nearEnd()) {
            if (next) { void loadMore(); return; }
            rail.scrollTo({left:0,behavior:'smooth'});
            return;
        }
        rail.scrollBy({left:step,behavior:'smooth'});
    }, 5000);
}
