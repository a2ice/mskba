import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { renderCatalogCount, readCatalogCount } from '../../resources/themes/mskba_app/js/catalog-count-value.js';

const read = path => readFileSync(new URL('../../' + path, import.meta.url), 'utf8');
function countNode(initial) {
    const text = { textContent: initial };
    const attrs = new Set();
    return {
        text,
        querySelector: selector => selector === '[data-catalog-count-text]' ? text : null,
        toggleAttribute(name, state) { if (state) attrs.add(name); else attrs.delete(name); },
        hasAttribute: name => attrs.has(name),
    };
}

test('desktop and mobile count values share loading, numeric and error states', () => {
    const desktop = countNode('7');
    const mobile = countNode('—');
    renderCatalogCount(mobile, readCatalogCount(desktop));
    assert.equal(mobile.text.textContent, '7');
    renderCatalogCount(desktop, '…');
    renderCatalogCount(mobile, readCatalogCount(desktop));
    for (const node of [desktop, mobile]) {
        assert.equal(node.hasAttribute('data-loading'), true);
        assert.equal(node.text.textContent, 'Идёт расчёт');
        assert.equal(readCatalogCount(node), '…');
    }
    for (const value of ['0', '125', '—']) {
        renderCatalogCount(desktop, value);
        renderCatalogCount(mobile, readCatalogCount(desktop));
        for (const node of [desktop, mobile]) {
            assert.equal(node.hasAttribute('data-loading'), false);
            assert.equal(readCatalogCount(node), value);
        }
    }
    assert.equal(readCatalogCount(null), null);
    renderCatalogCount(null, '…');
});

test('both counters reuse the three-dot component and support reduced motion', () => {
    const component = read('resources/themes/mskba_app/views/components/catalog-count-value.blade.php');
    const desktop = read('resources/themes/mskba_app/views/components/catalog-preview-count.blade.php');
    const mobile = read('resources/themes/mskba_app/views/partials/mobile-primary-bar.blade.php');
    const css = read('resources/themes/mskba_app/css/catalog-count-value.css');
    assert.match(desktop, /theme::components\.catalog-count-value/);
    assert.match(mobile, /theme::components\.catalog-count-value/);
    assert.equal((component.match(/<i><\/i>/g) ?? []).length, 3);
    assert.match(component, /aria-hidden="true"/);
    assert.match(css, /nth-child\(2\).*animation-delay: \.15s/);
    assert.match(css, /nth-child\(3\).*animation-delay: \.30s/);
    assert.match(css, /prefers-reduced-motion: reduce/);
});
