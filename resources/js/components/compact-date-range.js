// Native date input semantics stay intact; the compact text is only presentation.
export function compactDateLabel(value, empty = '') {
    if (!/^\d{4}-\d{2}-\d{2}$/.test(value)) return empty;
    const [year, month, day] = value.split('-').map(Number);
    const months = ['янв','фев','мар','апр','мая','июн','июл','авг','сен','окт','ноя','дек'];
    return months[month - 1] ? day + ' ' + months[month - 1] + ' ' + year : empty;
}
export function normalizeDateRange(from, to, edited) {
    if (from && to && from > to) return edited === 'to' ? [to, to] : [from, from];
    return [from, to];
}
export function syncCompactDateRange(root, edited = null) {
    const from = root.querySelector('[data-date-range-input="from"]');
    const to = root.querySelector('[data-date-range-input="to"]');
    if (!from || !to) return;
    if (from.type !== 'date' || to.type !== 'date') return;
    if (edited) {
        const [nextFrom, nextTo] = normalizeDateRange(from.value, to.value, edited);
        if (from.value !== nextFrom) from.value = nextFrom;
        if (to.value !== nextTo) to.value = nextTo;
    }
    for (const input of [from, to]) {
        const label = input.parentElement.querySelector('[data-date-range-label]');
        if (label) label.textContent = compactDateLabel(input.value, input.dataset.emptyLabel);
    }
    root.classList.add('is-enhanced');
}
if (typeof document !== 'undefined') {
    for (const root of document.querySelectorAll('[data-compact-date-range]')) syncCompactDateRange(root);
    for (const event of ['input', 'change']) {
        document.addEventListener(event, e => {
            const input = e.target.closest?.('[data-date-range-input]');
            if (input) syncCompactDateRange(input.closest('[data-compact-date-range]'), input.dataset.dateRangeInput);
        });
    }
    document.addEventListener('click', e => {
        const input = e.target.closest?.('[data-date-range-input]');
        if (input && typeof input.showPicker === 'function') {
            try { input.showPicker(); } catch (_) { /* Native browser interaction remains available. */ }
        }
    });
    document.addEventListener('reset', e => {
        const roots = e.target.querySelectorAll?.('[data-compact-date-range]');
        if (roots?.length) setTimeout(() => roots.forEach(root => syncCompactDateRange(root)), 0);
    });
}
