import {sectionActivationLine,visibleContentBottom,activeSectionAt,isDocumentEnd} from './components/section-scrollspy.js';

const selector = '[data-venue-rental-nav]';
let frame = 0;
const observed = new Set();
const resize = typeof ResizeObserver === 'undefined' ? null : new ResizeObserver(schedule);

function layout(nav) {
    // A Filament tabs/grid wrapper can establish an overflow container,
    // preventing native sticky from tracking the actual page scroll.
    // Keep the original in-flow space and fix the SAME navigation element
    // to the viewport only while its rental sections are being scrolled.
    const anchor = nav.closest('[data-venue-rental-nav-anchor]');
    const topbar = document.querySelector('.fi-topbar');
    const top = topbar && topbar.getClientRects().length ? Math.max(0, topbar.getBoundingClientRect().bottom) : 0;
    if (!anchor || !anchor.getClientRects().length) {
        nav.classList.remove('is-fixed');
        if (anchor) anchor.style.minHeight = '';
        return {top};
    }
    const bounds = anchor.getBoundingClientRect();
    const last = document.getElementById('venue-rental-settlement');
    const lastBottom = last?.getBoundingClientRect().bottom ?? Infinity;
    const height = nav.getBoundingClientRect().height;
    if (bounds.top <= top && lastBottom > top && height > 0) {
        anchor.style.minHeight = height + 'px';
        nav.style.setProperty('--venue-rental-nav-top', Math.min(top, lastBottom - height) + 'px');
        nav.style.setProperty('--venue-rental-nav-left', bounds.left + 'px');
        nav.style.setProperty('--venue-rental-nav-width', bounds.width + 'px');
        nav.classList.add('is-fixed');
    } else {
        nav.classList.remove('is-fixed');
        anchor.style.minHeight = '';
    }
    return {top};
}

function update() {
    frame = 0;
    const nav = document.querySelector(selector);
    const anchor = nav?.closest('[data-venue-rental-nav-anchor]');
    for (const element of observed) {
        if (element === nav || element === anchor || element === document.querySelector('.fi-topbar')) continue;
        resize?.unobserve(element); observed.delete(element);
    }
    if (!nav) return;
    for (const element of [nav, anchor, document.querySelector('.fi-topbar')]) {
        if (element && !observed.has(element)) {resize?.observe(element); observed.add(element);}
    }
    const {top} = layout(nav);
    if (!nav.getClientRects().length) return;
    const buttons = [...nav.querySelectorAll('[data-rental-nav-target]')];
    const sections = buttons.map(button => document.getElementById('venue-rental-' + button.dataset.rentalNavTarget)).filter(Boolean);
    const bounds = nav.getBoundingClientRect();
    const line = sectionActivationLine(Math.max(top, bounds.bottom), visibleContentBottom(window,document));
    const active = activeSectionAt(sections, line, isDocumentEnd(window,document));
    if (!active) return;
    for (const button of buttons) {
        const current = button.dataset.rentalNavTarget === active.dataset.venueRentalSection;
        if (current) {
            button.setAttribute('aria-current', 'location');
            const b = button.getBoundingClientRect(), n = nav.getBoundingClientRect();
            if (b.left < n.left || b.right > n.right) nav.scrollLeft += b.left - n.left - 8;
        } else button.removeAttribute('aria-current');
    }
}

function schedule() {
    if (!frame) frame = requestAnimationFrame(update);
}

document.addEventListener('click', event => {
    const button = event.target.closest?.('[data-rental-nav-target]');
    const nav = button?.closest(selector);
    if (!nav) {schedule(); return;}
    const target = document.getElementById('venue-rental-' + button.dataset.rentalNavTarget);
    if (!target) return;
    const {top} = layout(nav);
    target.style.scrollMarginTop = (top + nav.getBoundingClientRect().height + 12) + 'px';
    target.scrollIntoView({block:'start',behavior:window.matchMedia('(prefers-reduced-motion: reduce)').matches?'auto':'smooth'});
    schedule();
});
window.addEventListener('scroll', schedule, {passive:true,capture:true});
window.addEventListener('resize', schedule, {passive:true});
document.addEventListener('livewire:navigated', schedule);
const mutation = new MutationObserver(schedule);
mutation.observe(document.body,{childList:true,subtree:true});
schedule();
