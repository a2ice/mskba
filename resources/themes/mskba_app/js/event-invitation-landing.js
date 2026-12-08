for (const landing of document.querySelectorAll('[data-event-invitation-landing]')) {
    const toolbar = landing.querySelector('[data-invitation-sticky]');
    if (toolbar) {
        let pending = null;
        const update = () => {
            pending = null;
            const top = Number.parseFloat(getComputedStyle(toolbar).top);
            toolbar.classList.toggle('is-stuck', Number.isFinite(top) && window.scrollY > 0 && Math.abs(toolbar.getBoundingClientRect().top - top) <= 2);
        };
        const schedule = () => { if (pending === null) pending = requestAnimationFrame(update); };
        window.addEventListener('scroll', schedule, {passive:true});
        window.addEventListener('resize', schedule, {passive:true});
        window.addEventListener('mskba:header-visibility', schedule);
        schedule();
    }
    landing.querySelectorAll('[data-invitation-question]').forEach(button => button.addEventListener('click', event => {
        const target = landing.querySelector('#event-discussion');
        if (!target) return;
        event.preventDefault();
        target.scrollIntoView({block:'start', behavior:matchMedia('(prefers-reduced-motion: reduce)').matches?'instant':'smooth'});
        target.querySelector('form:not([hidden]) textarea:not([disabled])')?.focus({preventScroll:true});
    }));
}
