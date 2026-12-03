// Shared count presentation for the catalog form and mobile dock.
export function renderCatalogCount(node, value) {
    if (!node) return;
    const text = node.querySelector('[data-catalog-count-text]');
    if (!text) return;
    const loading = value === '…';
    node.toggleAttribute('data-loading', loading);
    const label = loading ? 'Идёт расчёт' : String(value);
    if (text.textContent !== label) text.textContent = label;
}

export function readCatalogCount(node) {
    if (!node) return null;
    return node.hasAttribute('data-loading')
        ? '…'
        : node.querySelector('[data-catalog-count-text]')?.textContent ?? null;
}
