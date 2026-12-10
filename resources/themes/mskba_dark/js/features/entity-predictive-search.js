document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('[data-entity-predictive-search]').forEach(initEntityPredictiveSearch);
});

export function initEntityPredictiveSearch(root) {
    const input = root.querySelector('[data-entity-predictive-input]');
    const value = root.querySelector('[data-entity-predictive-value]');
    const results = root.querySelector('[data-entity-predictive-results]');
    const clear = root.querySelector('[data-entity-predictive-clear]');
    const message = root.querySelector('[data-entity-predictive-message]');
    const staticOptions = [...root.querySelectorAll('[data-entity-predictive-option]')];
    const searchUrl = () => root.dataset.searchUrl || '';
    const minimumLength = Number(root.dataset.minimumLength || (searchUrl() ? 2 : 1));
    const required = root.dataset.required !== '0';
    let timer;
    let controller;
    let generation = 0;
    const submit = root.closest('form')?.querySelector('[data-entity-predictive-submit]');
    const selectedChip = root.querySelector('[data-entity-predictive-chip]');
    const selectedText = selectedChip?.querySelector('[data-entity-predictive-chip-label]');
    const updateSelection = () => {
        if (submit) submit.disabled = required && !value.value;
        if (selectedChip) selectedChip.hidden = !value.value;
        if (selectedText) selectedText.textContent = value.value ? input.value : '';
    };
    const closeResults = () => {
        results.classList.add('d-none');
        input.setAttribute('aria-expanded', 'false');
        input.removeAttribute('aria-activedescendant');
    };
    const invalidateRequest = () => {
        generation++;
        window.clearTimeout(timer);
        controller?.abort();
        controller = null;
        clear?.classList.remove('is-loading');
    };
    const visibleOptions = () => [...results.querySelectorAll('[data-entity-predictive-option]')].filter(option => !option.hidden);

    if (!(input instanceof HTMLInputElement) || !(value instanceof HTMLInputElement) || !(results instanceof HTMLElement)) return;

    updateSelection();
    const showMessage = (text, error = false) => {
        if (!(message instanceof HTMLElement)) return;
        message.textContent = text;
        message.classList.toggle('text-danger', error);
        message.classList.toggle('text-muted', !error);
    };
    const resetSelection = () => {
        value.value = '';
        value.dispatchEvent(new Event('change', { bubbles: true }));
        if (clear instanceof HTMLElement) clear.hidden = input.value === '';
        updateSelection();
    };
    const select = (id, label) => {
        input.value = label;
        value.value = id;
        value.dispatchEvent(new Event('change', { bubbles: true }));
        invalidateRequest();
        closeResults();
        if (clear instanceof HTMLElement) clear.hidden = false;
        updateSelection();
        showMessage(`Выбрано: ${label}`);
    };
    const bindOption = (option) => option.addEventListener('click', () => {
        if (option.dataset.selectionBlocked === '1') {
            resetSelection();
            showMessage(option.dataset.blockedMessage || 'Этот вариант недоступен.', true);
            return;
        }
        select(option.dataset.id || '', option.dataset.label || '');
    });
    const renderRemote = (candidates) => {
        const options = candidates.map((candidate, index) => {
            let href = null;
            if (candidate.disabled === true && typeof candidate.href === 'string') {
                try {
                    const target = new URL(candidate.href, window.location.origin);
                    if (target.origin === window.location.origin && /^#sent-invitation-\d+$/.test(target.hash)) {
                        href = document.getElementById?.(target.hash.slice(1)) ? target.hash : target.href;
                    }
                } catch {}
            }
            const option = document.createElement(href ? 'a' : 'button');
            if (href) option.href = href;
            else option.type = 'button';
            if (candidate.disabled === true) {
                option.dataset.selectionBlocked = '1';
                option.dataset.blockedMessage = candidate.meta || 'Этот вариант недоступен.';
                if (!href) option.setAttribute('aria-disabled', 'true');
            }
            option.className = 'predictive-search__item';
            option.dataset.entityPredictiveOption = '';
            option.setAttribute('role', 'option');
            option.setAttribute('aria-selected', 'false');
            if (results.id) option.id = results.id + '-' + index;
            option.dataset.id = candidate.id;
            option.dataset.label = candidate.name;
            const label = document.createElement('span');
            label.className = 'predictive-search__label';
            label.textContent = candidate.name;
            const meta = document.createElement('span');
            meta.className = 'predictive-search__meta';
            meta.textContent = (candidate.meta || '') + (href ? ' · Перейти к приглашению' : '');
            option.append(label, meta);
            bindOption(option);
            return option;
        });
        results.replaceChildren(...options);
        results.classList.toggle('d-none', options.length === 0);
        input.setAttribute('aria-expanded', String(options.length > 0));
        showMessage(options.length ? 'Выберите вариант из списка.' : 'Подходящих вариантов не найдено.');
    };

    staticOptions.forEach(bindOption);
    input.addEventListener('input', () => {
        resetSelection();
        invalidateRequest();
        closeResults();
        const query = input.value.trim();
        if (query.length < minimumLength) {
            closeResults();
            showMessage(`Введите не менее ${minimumLength} символов.`);
            return;
        }
        if (!searchUrl()) {
            let visible = 0;
            staticOptions.forEach((option) => {
                const matches = (option.dataset.label || '').toLocaleLowerCase('ru').includes(query.toLocaleLowerCase('ru'));
                option.hidden = !matches;
                if (matches) visible++;
            });
            results.classList.toggle('d-none', visible === 0);
            input.setAttribute('aria-expanded', String(visible > 0));
            showMessage(visible ? 'Выберите вариант из списка.' : 'Подходящих вариантов не найдено.');
            return;
        }
        const revision = generation;
        timer = window.setTimeout(async () => {
            const active = new AbortController();
            controller = active;
            clear?.classList.add('is-loading');
            if (clear instanceof HTMLElement) clear.hidden = false;
            try {
                const url = new URL(searchUrl(), window.location.origin);
                url.searchParams.set(root.dataset.searchParam || 'q', query);
                const response = await fetch(url, { credentials: 'same-origin', headers: { Accept: 'application/json' }, signal: active.signal });
                if (!response.ok) throw new Error('Не удалось выполнить поиск.');
                const payload = await response.json();
                if (revision !== generation || active.signal.aborted || input.value.trim() !== query) return;
                renderRemote(payload[root.dataset.resultsKey || 'candidates'] || []);
            } catch (error) {
                if (revision === generation && error.name !== 'AbortError') showMessage(error.message, true);
            } finally {
                if (controller === active) {
                    controller = null;
                    clear?.classList.remove('is-loading');
                }
            }
        }, 250);
    });
    const clearSelection = () => {
        invalidateRequest();
        input.value = '';
        resetSelection();
        closeResults();
        if (clear instanceof HTMLElement) clear.hidden = true;
        showMessage(`Введите не менее ${minimumLength} символов.`);
        input.focus();
    };
    clear?.addEventListener('click', clearSelection);
    selectedChip?.querySelector('button')?.addEventListener('click', clearSelection);
    root.addEventListener('keydown', event => {
        if (results.classList.contains('d-none')) return;
        const options = visibleOptions();
        const activeIndex = options.indexOf(document.activeElement);
        if (event.key === 'Escape') {
            event.preventDefault();
            event.stopPropagation();
            invalidateRequest();
            closeResults();
            input.focus();
        } else if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            if (!options.length) return;
            event.preventDefault();
            const next = event.key === 'ArrowDown'
                ? Math.min(activeIndex + 1, options.length - 1)
                : activeIndex < 0 ? options.length - 1 : Math.max(activeIndex - 1, 0);
            options[next].focus();
        } else if (event.key === 'Enter' && document.activeElement === input && options.length) {
            event.preventDefault();
            options[0].click();
        }
    });
    root.closest('dialog')?.addEventListener('close', () => { invalidateRequest(); closeResults(); });
    root.closest('form')?.addEventListener('submit', (event) => {
        if (input.disabled || value.disabled) return;
        if (value.value || (!required && input.value.trim() === '')) return;
        event.preventDefault();
        showMessage(
            required
                ? 'Сначала выберите вариант из списка.'
                : 'Выберите вариант из списка или очистите поле.',
            true,
        );
        input.focus();
    });
}
