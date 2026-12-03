import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';

const read = path => readFileSync(new URL('../../' + path, import.meta.url), 'utf8');
const source = read('resources/themes/mskba_app/js/venue-metro-picker.js');

function element() {
    const handlers = new Map();
    const attributes = new Map();
    return {
        children: [], hidden: true, disabled: false, value: '', textContent: '',
        style: { setProperty() {} }, classList: { toggle() {} },
        get childElementCount() { return this.children.length; },
        append(...nodes) { this.children.push(...nodes); },
        replaceChildren() { this.children = []; },
        setAttribute(k,v) { attributes.set(k,v); },
        removeAttribute(k) { attributes.delete(k); },
        getAttribute(k) { return attributes.get(k); },
        addEventListener(name,fn) { handlers.set(name,fn); },
        dispatchEvent(event) { handlers.get(event.type)?.(event); },
        emit(type, extra = {}) { this.dispatchEvent({type, preventDefault() {}, ...extra}); },
        focus() { this.emit('focus'); },
        click() { this.emit('click'); },
        querySelectorAll() { return this.children; },
    };
}

function fixture() {
    const select = element(), search = element(), list = element(), chips = element();
    list.id = 'metro-options';
    select.options = [
        { textContent: 'Динамо (Замоскворецкая)', dataset: { lineColor: '#4FB04F', lineName: 'Замоскворецкая' }, selected: false },
        { textContent: 'Сокол (Замоскворецкая)', dataset: { lineColor: '#4FB04F', lineName: 'Замоскворецкая' }, selected: false },
        { textContent: 'Петровский парк (Большая кольцевая)', dataset: { lineColor: '#88CDCF', lineName: 'Большая кольцевая' }, selected: false },
    ];
    const picker = {
        hasAttribute: key => key === 'data-venue-catalog-metro',
        querySelector: key => ({
            '[data-venue-metro-select]': select, '[data-venue-metro-search]': search,
            '[data-venue-metro-options]': list, '[data-venue-metro-chips]': chips,
        })[key],
        contains: () => true,
    };
    let ready;
    const document = {
        addEventListener(name, fn) { if (name === 'DOMContentLoaded') ready = fn; },
        querySelectorAll: () => [picker],
        createElement: element,
    };
    class Event { constructor(type) { this.type = type; } }
    runInNewContext(source, {document, Event});
    ready();
    return { select, search, list, chips, type(value) { search.value = value; search.emit('input'); } };
}

test('empty focus, whitespace and ArrowDown never show arbitrary metro options', () => {
    const h = fixture();
    h.search.focus();
    assert.equal(h.list.hidden, true);
    assert.equal(h.list.childElementCount, 0);
    h.type('   ');
    h.search.emit('keydown', {key:'ArrowDown'});
    assert.equal(h.list.hidden, true);
    assert.equal(h.search.getAttribute('aria-expanded'), 'false');
});

test('station and line queries match; choosing a station hides list and preserves multi-selection', () => {
    const h = fixture();
    h.type('дин');
    assert.equal(h.list.childElementCount, 1);
    assert.equal(h.list.hidden, false);
    h.list.children[0].click();
    assert.equal(h.select.options[0].selected, true);
    assert.equal(h.chips.childElementCount, 1);
    assert.equal(h.search.value, '');
    assert.equal(h.list.hidden, true);
    h.type('Замоскворецкая');
    assert.equal(h.list.childElementCount, 1);
    h.list.children[0].click();
    assert.equal(h.select.options[1].selected, true);
    assert.equal(h.chips.childElementCount, 2);
    assert.equal(h.list.hidden, true);
    h.type('Петр');
    assert.equal(h.list.hidden, false);
    h.type('');
    assert.equal(h.list.hidden, true);
    assert.equal(h.list.childElementCount, 0);
    assert.equal(h.chips.childElementCount, 2);
});

test('actual input CSS preserves the 16px iOS contract in the component and the more specific catalog rule', () => {
    const editor = read('resources/themes/mskba_app/css/venue-editor.css');
    const catalog = read('resources/themes/mskba_app/css/venue-catalog.css');
    const legacy = read('resources/themes/mskba_dark/css/tom-select.css');
    assert.match(editor, /\.app-venue-metro__search>input\{[^}]*font-size:16px/);
    assert.match(catalog, /\.app-venues-catalog__filters \[data-venue-catalog-metro\] \.app-venue-metro__search>input\{font-size:16px\}/);
    assert.match(legacy, /\.metro_select\[data-venue-geography-metro\] \+ \.ts-wrapper \.ts-control input\{font-size:16px/);
});

test('suggestions show station and line as separate text without parentheses; selected label stays unchanged', () => {
    const h = fixture();
    h.type('дин');
    const [dot, text] = h.list.children[0].children;
    assert.equal(dot.className, 'app-venue-metro__dot');
    assert.equal(text.children[0].className, 'app-venue-metro__option-name');
    assert.equal(text.children[0].textContent, 'Динамо');
    assert.equal(text.children[1].className, 'app-venue-metro__option-line');
    assert.equal(text.children[1].textContent, 'Замоскворецкая');
    h.list.children[0].click();
    assert.equal(h.chips.children[0].children[1].textContent, 'Динамо (Замоскворецкая)');
    h.type('Большая кольцевая');
    assert.equal(h.list.children[0].children[1].children[0].textContent, 'Петровский парк');
    const css = read('resources/themes/mskba_app/css/venue-editor.css');
    assert.match(css, /\.app-venue-metro__option-line\{[^}]*font-weight:300/);
});
