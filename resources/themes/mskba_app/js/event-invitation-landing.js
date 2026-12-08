for (const landing of document.querySelectorAll('[data-event-invitation-landing]')) {
    // The shared details control also works by tap and keyboard without hover.
    landing.querySelectorAll('.event-invitation-landing__price-line [data-event-comment-tooltip]').forEach(details => {
        details.addEventListener('pointerenter', event => {
            if (event.pointerType === 'mouse') details.open = true;
        });
        details.addEventListener('pointerleave', event => {
            if (event.pointerType === 'mouse' && !details.contains(document.activeElement)) details.open = false;
        });
    });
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
        const target = landing.querySelector(button.getAttribute('href') === '#invitation-private-discussion' ? '#invitation-private-discussion' : '#event-discussion');
        if (!target) return;
        event.preventDefault();
        target.scrollIntoView({block:'start', behavior:matchMedia('(prefers-reduced-motion: reduce)').matches?'instant':'smooth'});
        target.querySelector('textarea:not([disabled])')?.focus({preventScroll:true});
    }));

    landing.addEventListener('click', event => {
        const opener = event.target.closest('[data-invitation-open]');
        if (opener) {
            const dialog = document.getElementById(opener.dataset.invitationOpen);
            if (dialog instanceof HTMLDialogElement && landing.contains(dialog) && !dialog.open) dialog.showModal();
        }
        const closer = event.target.closest('[data-invitation-close]');
        if (closer) closer.closest('dialog')?.close();
    });
    landing.querySelectorAll('dialog[data-invitation-auto-open]').forEach(dialog => {
        if (!dialog.open) dialog.showModal();
    });
}
