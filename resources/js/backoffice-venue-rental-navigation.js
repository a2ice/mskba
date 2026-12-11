import {sectionActivationLine,visibleContentBottom,activeSectionAt,isDocumentEnd} from './components/section-scrollspy.js';

const selector = '[data-venue-rental-nav]';
let frame = 0;
const observed = new Set();
const resize = typeof ResizeObserver === 'undefined' ? null : new ResizeObserver(schedule);

function layout(nav) {
    // Filament wraps schema Views in a grid item. That item, not the
    // short nav inside it, must stick within the shared section grid.
    const sticky = nav.closest('.fi-sc-component') ?? nav;
    sticky.classList.add('venue-rental-nav-sticky');
    const topbar = document.querySelector('.fi-topbar');
    const top = topbar && topbar.getClientRects().length ? Math.max(0, topbar.getBoundingClientRect().bottom) : 0;
    sticky.style.setProperty('--venue-rental-nav-top', top + 'px');
    return {sticky, top};
}

function update() {
    frame = 0;
    const nav = document.querySelector(selector);
    for (const element of observed) {
        if (element === nav || element === document.querySelector('.fi-topbar')) continue;
        resize?.unobserve(element); observed.delete(element);
    }
    if (!nav) return;
    for (const element of [nav, document.querySelector('.fi-topbar')]) {
        if (element && !observed.has(element)) {resize?.observe(element); observed.add(element);}
    }
    if (!nav.getClientRects().length) return;
    const {sticky, top} = layout(nav);
    const buttons = [...nav.querySelectorAll('[data-rental-nav-target]')];
    const sections = buttons.map(button => document.getElementById('venue-rental-' + button.dataset.rentalNavTarget)).filter(Boolean);
    const bounds = sticky.getBoundingClientRect();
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
    const {sticky,top} = layout(nav);
    target.style.scrollMarginTop = (top + sticky.getBoundingClientRect().height + 12) + 'px';
    target.scrollIntoView({block:'start',behavior:window.matchMedia('(prefers-reduced-motion: reduce)').matches?'auto':'smooth'});
    schedule();
});
window.addEventListener('scroll', schedule, {passive:true,capture:true});
window.addEventListener('resize', schedule, {passive:true});
document.addEventListener('livewire:navigated', schedule);
const mutation = new MutationObserver(schedule);
mutation.observe(document.body,{childList:true,subtree:true});
schedule();
