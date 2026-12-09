import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';
import test from 'node:test';

const source = readFileSync(
    new URL('../../resources/themes/mskba_app/js/header.js', import.meta.url),
    'utf8',
).replace('if (import.meta.hot) import.meta.hot.dispose(() => controller.abort());', '');

function mountHeader(storage = new Map(), hasContextBar = true, pinHidden = false, mobile = false, safeTop = 0) {
    const callbacks = new Map();
    const headerCallbacks = new Map();
    const pinCallbacks = new Map();
    const pinAttributes = new Map();
    const pin = {
        hidden: pinHidden,
        title: '',
        setAttribute: (name, value) => pinAttributes.set(name, value),
        addEventListener: (name, cb) => {
            if (!pinCallbacks.has(name)) pinCallbacks.set(name, []);
            pinCallbacks.get(name).push(cb);
        },
    };
    const frames = [];
    const cssVars = new Map();
    const classes = new Set();
    const classList = {
        toggle: (name, enabled) => enabled ? classes.add(name) : classes.delete(name),
        contains: name => classes.has(name),
    };
    const header = {
        offsetHeight: 80,
        classList,
        querySelector: () => null,
        contains: () => false,
        addEventListener: (name, cb) => {
            if (!headerCallbacks.has(name)) headerCallbacks.set(name, []);
            headerCallbacks.get(name).push(cb);
        },
        getBoundingClientRect: () => ({ bottom: safeTop + 80 - window.scrollY }),
    };
    const context = {
        offsetHeight: 44,
        querySelector: selector => selector === '[data-app-header-pin]' ? pin : null,
        getBoundingClientRect: () => ({ bottom: (Number.parseFloat(cssVars.get('--app-visible-header-height')) || 0) + 44 }),
    };
    const listen = (name, cb) => {
        if (!callbacks.has(name)) callbacks.set(name, []);
        callbacks.get(name).push(cb);
    };
    const document = {
        querySelectorAll: () => [],
        querySelector: selector => ({
            '[data-app-header]': header,
            '[data-app-context-bar]': hasContextBar ? context : null,
        })[selector] || null,
        addEventListener: listen,
        activeElement: null,
        body: {},
        documentElement: { style: { setProperty: (key, val) => cssVars.set(key, val) } },
    };
    const window = {
        scrollY: 0,
        getComputedStyle: () => ({ paddingTop: safeTop + 'px' }),
        matchMedia: query => ({ matches: mobile && query === '(max-width: 767px)' }),
        sessionStorage: {
            getItem: key => storage.get(key) ?? null,
            setItem: (key, value) => storage.set(key, value),
        },
        addEventListener: listen,
        dispatchEvent: () => {},
        requestAnimationFrame: callback => { frames.push(callback); return frames.length; },
    };

    runInNewContext(source, {
        document, window, AbortController, CustomEvent: class {
            constructor(type, options) { this.type = type; this.detail = options.detail; }
        },
    });

    const emit = (eventName, event = {}) => {
        for (const cb of callbacks.get(eventName) || []) cb(event);
        while (frames.length) frames.shift()();
    };

    return {
        classes,
        cssVars,
        scrollTo(y) {
            window.scrollY = y;
            emit('scroll');
        },
        moveMouse(y) { emit('pointermove', { pointerType: 'mouse', clientY: y }); },
        enterHeader(pointerType = 'mouse') {
            for (const cb of headerCallbacks.get('pointerenter') || []) cb({ pointerType });
            while (frames.length) frames.shift()();
        },
        clickPin() {
            for (const cb of pinCallbacks.get('click') || []) cb({});
            while (frames.length) frames.shift()();
        },
        get pressed() { return pinAttributes.get('aria-pressed'); },
        get pinLabel() { return pinAttributes.get('aria-label'); },
        get savedPin() { return storage.get('mskba:header-pinned'); },
    };
}

test('all widths use natural header scrolling, independent of direction or pin preference', () => {
    for (const mobile of [false, true]) {
        const storage = new Map([['mskba:header-pinned', '1']]);
        const page = mountHeader(storage, true, true, mobile);
        assert.equal(page.cssVars.get('--app-sticky-offset'), '124px');
        for (const y of [500, 300, 600, 100, 80]) {
            page.scrollTo(y);
            assert.equal(page.classes.has('is-scroll-revealed'), false);
            assert.equal(page.cssVars.get('--app-visible-header-height'), '0px');
            assert.equal(page.cssVars.get('--app-sticky-offset'), '44px');
        }
        for (const y of [60, 40, 20, 0, 20, 40, 80]) {
            page.scrollTo(y);
            assert.equal(page.cssVars.get('--app-visible-header-height'), (80-y)+'px');
            assert.equal(page.cssVars.get('--app-sticky-offset'), (124-y)+'px');
        }
        page.clickPin();
        assert.equal(page.cssVars.get('--app-sticky-offset'), '44px');
    }
});

test('header without a contextual bar publishes only the visible upper row', () => {
    const page = mountHeader(new Map(), false);
    page.scrollTo(400);
    page.scrollTo(200);
    assert.equal(page.cssVars.get('--app-sticky-offset'), '0px');
    page.scrollTo(25);
    assert.equal(page.cssVars.get('--app-sticky-offset'), '55px');
});

test('only the contextual row owns the hamburger; the unified panel has independently scrolling navigation and icon actions', () => {
    const read = path => readFileSync(new URL('../../resources/themes/mskba_app/'+path, import.meta.url), 'utf8');
    assert.doesNotMatch(read('views/partials/header.blade.php'), /data-app-mobile-nav/);
    const markup = read('views/partials/context-bar.blade.php');
    assert.match(markup, /data-app-context-actions/);
    assert.match(markup, /navigation\.mskba-unified-menu/);
    assert.doesNotMatch(markup, /data-app-header-pin/);
    const panel = readFileSync(new URL('../../resources/views/navigation/mskba-unified-menu.blade.php', import.meta.url), 'utf8');
    assert.match(panel, /app-unified-menu__navigation mskba-scroll/);
    assert.match(panel, /app-unified-menu__actions mskba-scroll/);
    assert.match(panel, /data-context-help/);
    assert.match(panel, /in_array\(\$item\['label'\], \['Еще', 'Ещё'\], true\)[\s\S]*?@include\('navigation\.mskba-unified-menu-account'\)[\s\S]*?@if \(\$children !== \[\]\)/);
    assert.doesNotMatch(panel, /menuMessagesUrl|Сообщения/);
    const account = readFileSync(new URL('../../resources/views/navigation/mskba-unified-menu-account.blade.php', import.meta.url), 'utf8');
    assert.match(account, /Личный кабинет/);
    assert.match(account, /Завершить регистрацию/);
    assert.match(account, /Войти в аккаунт/);
    assert.doesNotMatch(account, /menuMessagesUrl|Сообщения/);
    const menuCss = read('css/context-bar.css');
    assert.equal((menuCss.match(/min\(450px, max\(100px,/g) || []).length, 2);
    assert.match(menuCss, /\.app-context-actions > \.app-unified-menu\s*\{[^}]*flex-direction: column;[^}]*height: auto;[^}]*max-height: var\(--unified-menu-max-height\)/);
    assert.match(menuCss, /\.app-unified-menu__navigation\s*\{[^}]*flex: 1 1 auto;[^}]*background: var\(--surface\);[^}]*overflow-y: auto/);
    assert.match(menuCss, /html\[data-appearance-mode="light"\] \.app-unified-menu__navigation \{ background: #fff; \}/);
    assert.match(menuCss, /\.app-unified-menu__actions\s*\{[^}]*flex: 0 0 auto;[^}]*justify-content: space-around;[^}]*padding: 8px/);
    assert.match(read('css/header.css'), /\.app-site-header\s*\{[^}]*position: relative/);
});

test('compact toolbar follows sticky top and squares corners only when stuck', () => {
    const script = readFileSync(new URL('../../resources/themes/mskba_app/js/catalog-sticky-toolbar.js', import.meta.url), 'utf8')
        .replace('import.meta.hot', 'false').replace('import.meta.hot.dispose', '(() => {})');
    const css = readFileSync(new URL('../../resources/themes/mskba_app/css/catalog-controls.css', import.meta.url), 'utf8');
    assert.match(css, /\.panel\.app-category-toolbar--compact\{[^}]*top:var\(--app-sticky-offset,136px\)/);
    assert.match(css, /\.panel\.app-category-toolbar--compact\.is-stuck\{border-top-left-radius:0;border-top-right-radius:0\}/);
    assert.match(css, /\.app-venues-catalog__sidebar,\.app-category__sidebar,\.app-shop--catalog \.app-shop__sidebar\{\s*transition:top \.28s cubic-bezier\(\.22,\.61,\.36,1\),max-height/);

    const events = new Map(), frames = [], classes = new Set();
    let top = 40, rectTop = 100, position = 'sticky';
    const toolbar = {
        classList: { toggle: (name, value) => value ? classes.add(name) : classes.delete(name) },
        getClientRects: () => [1],
        getBoundingClientRect: () => ({ top: rectTop }),
        addEventListener: () => {},
    };
    const window = {
        scrollY: 100,
        getComputedStyle: () => ({ top: top + 'px', position }),
        addEventListener: (name, cb) => events.set(name, cb),
        requestAnimationFrame: cb => { frames.push(cb); return frames.length; },
    };
    runInNewContext(script, { window, document: { querySelector: () => toolbar }, AbortController });
    const flush = () => { while (frames.length) frames.shift()(); };
    const scroll = () => { events.get('scroll')(); flush(); };
    flush();
    assert.equal(classes.has('is-stuck'), false);
    rectTop = 40;
    scroll();
    assert.equal(classes.has('is-stuck'), true);
    top = rectTop = 120;
    scroll();
    assert.equal(classes.has('is-stuck'), true);
    position = 'static';
    events.get('resize')();
    flush();
    assert.equal(classes.has('is-stuck'), false);
});


test('safe top is reserved once, including after the main header scrolls out', () => {
    const page = mountHeader(new Map(), true, false, true, 88);
    assert.equal(page.cssVars.get('--app-sticky-offset'), '212px');
    page.scrollTo(40);
    assert.equal(page.cssVars.get('--app-visible-header-height'), '40px');
    assert.equal(page.cssVars.get('--app-sticky-offset'), '172px');
    page.scrollTo(500);
    assert.equal(page.cssVars.get('--app-sticky-offset'), '132px');
});
