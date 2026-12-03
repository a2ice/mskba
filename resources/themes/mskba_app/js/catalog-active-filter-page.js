import {mountActiveFilters} from './catalog-active-filters.js';
import {removeCatalogFilterParams} from './catalog-filter-url.js';
import {syncCompactDateRange} from '../../../js/components/compact-date-range.js';

const page = document.querySelector('[data-catalog-active-filter-page]');
const strip = page?.querySelector('[data-active-filters][data-active-filter-source-url]');

if (page && strip) {
    const region = page.querySelector('[data-catalog-result-region]');
    let activeRequest = null;
    let usedAjax = false;

    const fields = form => [...form.querySelectorAll('input, select, textarea')]
        .filter(field => !field.closest('dialog') && !['submit', 'button', 'reset', 'file'].includes(field.type));
    const signature = field => [field.tagName, field.type, field.name,
        field.type === 'checkbox' || field.type === 'radio' ? field.value : '',
        field.name ? '' : field.id || [...field.attributes].filter(a => a.name.startsWith('data-')).map(a => a.name).join(',')].join('|');
    const nativeHidden = field => field.type === 'hidden' && ![...field.attributes].some(a => a.name.startsWith('data-'));

    // The mobile dock moves the original filter form, so preserve existing nodes
    // and their listeners. Validate the entire update before changing any DOM.
    function formPlan(nextPage) {
        const plans = [];
        for (const fresh of nextPage.querySelectorAll('form[data-catalog-preview-endpoint]')) {
            const current = document.getElementById(fresh.id);
            if (!(current instanceof HTMLFormElement)) return null;
            const oldFields = fields(current).filter(field => !nativeHidden(field));
            const newFields = fields(fresh).filter(field => !nativeHidden(field));
            if (oldFields.length !== newFields.length || oldFields.some((field,i) => signature(field) !== signature(newFields[i]))) return null;
            if (oldFields.some((field,i)=>field.matches('[data-venue-metro-select]') &&
                [...field.options].map(o=>o.value).join('|') !== [...newFields[i].options].map(o=>o.value).join('|'))) return null;
            const hidden = fields(current).filter(nativeHidden);
            const newHidden = fields(fresh).filter(nativeHidden);
            plans.push({current, fresh, pairs:oldFields.map((field,i)=>[field,newFields[i]]), hidden, newHidden});
        }
        return plans.length ? plans : null;
    }

    function syncField(current, fresh) {
        if (current.tagName === 'SELECT') {
            const oldOptions = [...current.options], newOptions = [...fresh.options];
            if (oldOptions.length !== newOptions.length || oldOptions.some((option,i) =>
                option.value !== newOptions[i].value || option.textContent !== newOptions[i].textContent)) {
                // Metro keeps references to station options. Its options are
                // stable per catalog request; a changed list requires reload.
                current.replaceChildren(...[...fresh.children].map(node=>node.cloneNode(true)));
            }
            [...current.options].forEach((option,i) => { option.defaultSelected = !!newOptions[i]?.selected; });
            if (current.multiple) [...current.options].forEach((option,i) => { option.selected = !!newOptions[i]?.selected; });
            else current.selectedIndex = fresh.selectedIndex;
        } else if (current.type === 'checkbox' || current.type === 'radio') {
            current.checked = fresh.checked;
            current.defaultChecked = fresh.checked;
        } else {
            for (const attr of ['min','max','step']) {
                if (fresh.hasAttribute(attr)) current.setAttribute(attr,fresh.getAttribute(attr));
                else current.removeAttribute(attr);
            }
            current.value = fresh.value;
            current.defaultValue = fresh.value;
        }
        // Keep the duplicate search field disabled when the dock uses the
        // existing toolbar search as the single actual search control.
        const search = page.querySelector('.app-category-toolbar__search');
        if (!(current.type === 'search' && current.name && current.disabled && search?.form === current.form)) {
            current.disabled = fresh.disabled;
        }
    }

    function syncForms(plans, total) {
        for (const {current,fresh,pairs,hidden,newHidden} of plans) {
            current.action = fresh.action;
            if (fresh.hasAttribute('data-venue-landing-filter-count')) current.dataset.venueLandingFilterCount = fresh.dataset.venueLandingFilterCount;
            else delete current.dataset.venueLandingFilterCount;
            hidden.forEach(field=>field.remove());
            for (const field of newHidden) current.prepend(field.cloneNode(true));
            for (const [field,next] of pairs) syncField(field,next);
            for (const selector of ['[data-venue-geography-district-field]','[data-catalog-range-options]','[data-venue-interest-options]','[data-nearby-options]']) {
                const before = current.querySelector(selector), after = fresh.querySelector(selector);
                if (before && after) before.hidden = after.hidden;
            }
            for (const selector of ['[data-venue-type-summary]','[data-nearby-radius-value]','[data-catalog-range-value]']) {
                const before = current.querySelector(selector), after = fresh.querySelector(selector);
                if (before && after) before.textContent = after.textContent;
            }
            const price = current.querySelector('[data-shop-price-range]'), nextPrice = fresh.querySelector('[data-shop-price-range]');
            if (price && nextPrice) {
                price.dataset.priceFloor = nextPrice.dataset.priceFloor;
                price.dataset.priceCeiling = nextPrice.dataset.priceCeiling;
            }
            current.querySelectorAll('[data-compact-date-range]').forEach(node=>syncCompactDateRange(node));
            current.dispatchEvent(new CustomEvent('mskba:catalog-applied', {detail:{total}}));
            current.dispatchEvent(new CustomEvent('mskba:catalog-preview-reset', {detail:{total}}));
        }
    }

    const linkSignature = node => [node.tagName, node.classList.contains('app-catalog-tools__icon'),
        node.getAttribute('data-sort-asc') || '', node.getAttribute('aria-label') || '',
        node.hasAttribute('data-venue-distance-option'), node.textContent.trim()].join('|');

    function toolbarPlan(nextPage) {
        const current = page.querySelector('.app-catalog-tools'), fresh = nextPage.querySelector('.app-catalog-tools');
        if (!current || !fresh) return null;
        const oldLinks = [...current.querySelectorAll('a[href]')], newLinks = [...fresh.querySelectorAll('a[href]')];
        if (oldLinks.length !== newLinks.length) return null;
        // Venue direction arrows have dynamic labels; match stable order and
        // the named sort controls, not user preference-dependent labels.
        const stable = node => node.hasAttribute('data-venue-sort-direction') ? 'sort-direction'
            : node.hasAttribute('data-venue-sort-name') ? node.textContent.trim() : linkSignature(node);
        if (oldLinks.some((link,i)=>stable(link)!==stable(newLinks[i]))) {
            // A selected ordinary sort link can gain a visible checkmark.
            const basic = node => [node.classList.contains('app-catalog-tools__icon'),node.getAttribute('aria-label')||'',node.textContent.replace('✓','').trim()].join('|');
            if (oldLinks.some((link,i)=>!link.hasAttribute('data-venue-sort-direction') && basic(link)!==basic(newLinks[i]))) return null;
        }
        const oldRows=[...current.querySelectorAll('[data-venue-sort-row]')], newRows=[...fresh.querySelectorAll('[data-venue-sort-row]')];
        if (oldRows.length!==newRows.length) return null;
        return {current,fresh,links:oldLinks.map((link,i)=>[link,newLinks[i]]),rows:oldRows.map((row,i)=>[row,newRows[i]])};
    }
    function syncLinks(current, fresh) {
        current.href = fresh.href;
        for (const attr of ['aria-current','aria-label','title']) {
            if (fresh.hasAttribute(attr)) current.setAttribute(attr,fresh.getAttribute(attr));
            else current.removeAttribute(attr);
        }
        for (const name of ['is-active','is-selected']) current.classList.toggle(name,fresh.classList.contains(name));
    }
    function syncToolbar(plan,nextPage) {
        for (const [current,fresh] of plan.links) syncLinks(current,fresh);
        for (const [current,fresh] of plan.rows) {
            for (const key of ['sortDirection','sortSelected']) current.dataset[key] = fresh.dataset[key];
            current.classList.toggle('is-selected',fresh.classList.contains('is-selected'));
        }
        const summary=plan.current.querySelector('.app-catalog-tools__sort>summary'), nextSummary=plan.fresh.querySelector('.app-catalog-tools__sort>summary');
        if (summary && nextSummary) summary.classList.toggle('is-active',nextSummary.classList.contains('is-active'));
        const search=page.querySelector('.app-category-toolbar__search'), nextSearch=nextPage.querySelector('.app-category-toolbar__search');
        if (search && nextSearch) {
            search.value=nextSearch.value; search.defaultValue=nextSearch.value;
        }
    }

    function syncNavigation(current, fresh) {
        if (!current || !fresh) return;
        const links = [...current.querySelectorAll('nav a[href], a.app-catalog-tools__reset[href]')];
        const candidates = [...fresh.querySelectorAll('nav a[href], a.app-catalog-tools__reset[href]')];
        for (const link of links) {
            const match = candidates.find(a=>a.textContent.trim()===link.textContent.trim()
                && a.classList.contains('app-catalog-tools__reset')===link.classList.contains('app-catalog-tools__reset'));
            if (match) syncLinks(link,match);
        }
    }
    function syncNav(nextPage,plans) {
        syncNavigation(page.querySelector('[data-catalog-sidebar]'),nextPage.querySelector('[data-catalog-sidebar]'));
        for (const {current,fresh} of plans) {
            syncNavigation(current,fresh);
            if (current.closest('[data-context-filter-host]')) {
                const oldBody=current.closest('[data-context-filter-host]').firstElementChild;
                const newBody=fresh.closest('.app-category__mobile-filters-body, .app-shop__mobile-filters-body') || fresh;
                syncNavigation(oldBody,newBody);
            } else if (current.closest('.app-category__mobile-filters-body, .app-shop__mobile-filters-body')) {
                syncNavigation(current.closest('.app-category__mobile-filters-body, .app-shop__mobile-filters-body'),
                    fresh.closest('.app-category__mobile-filters-body, .app-shop__mobile-filters-body'));
            }
        }
    }

    // Keep the results grid itself (parallax/observers) and event creation
    // dialogs (draft state and their existing listeners), replace the cards
    // and adjacent server-rendered pagination/count/map markup.
    function syncResults(nextRegion) {
        const oldGrid=region.querySelector('[data-default-category-results]');
        const newGrid=nextRegion.querySelector('[data-default-category-results]');
        if (oldGrid && newGrid) {
            const preserved=[...oldGrid.children].filter(node=>node.matches('dialog, style, script') || node.querySelector('[data-quick-event-dialog]'));
            const incoming=[...newGrid.children].filter(node=>!node.matches('dialog, style, script') && !node.querySelector('[data-quick-event-dialog]'));
            oldGrid.replaceChildren(...preserved,...incoming);
            newGrid.replaceWith(oldGrid);
        }
        region.replaceChildren(...nextRegion.children);
    }

    const navigate = url => {
        location.assign(url.href);
        // Keep the pending UI intact until the ordinary GET navigation replaces it.
        return new Promise(()=>{});
    };
    async function apply(keys) {
        const source = new URL(strip.dataset.activeFilterSourceUrl, location.href);
        const operations = [...strip.querySelectorAll('[data-active-filter-key]')]
            .filter(chip=>keys.includes(chip.dataset.activeFilterKey))
            .flatMap(chip=>JSON.parse(chip.dataset.activeFilterRemoveParams || '[]'));
        if (!operations.length || source.origin!==location.origin) throw new Error('Invalid filter state');
        const url=removeCatalogFilterParams(source.href,operations);
        activeRequest?.abort();
        const controller=new AbortController();
        activeRequest=controller;
        try {
            const response=await fetch(url, {credentials:'same-origin',headers:{Accept:'text/html'},cache:'no-store',signal:controller.signal});
            if (!response.ok) throw new Error('HTTP '+response.status);
            const finalUrl=new URL(response.url);
            if (finalUrl.origin!==location.origin) throw new Error('Unexpected origin');
            const html=await response.text();
            if (controller.signal.aborted) throw new Error('Aborted');
            const next=new DOMParser().parseFromString(html,'text/html');
            const nextPage=next.getElementById(page.id);
            const nextStrip=nextPage?.querySelector('[data-active-filters][data-active-filter-source-url]');
            const nextRegion=nextPage?.querySelector('[data-catalog-result-region]');
            if (!nextPage || !nextStrip || !nextRegion) throw new Error('Unexpected catalog response');
            // SEO landing transitions and conditional form structure changes
            // keep their normal canonical server navigation, rather than
            // risk a stale title, breadcrumbs, auth or incompatible widgets.
            if (finalUrl.pathname!==location.pathname) return navigate(finalUrl);
            const forms=formPlan(nextPage), toolbar=toolbarPlan(nextPage);
            if (!forms || !toolbar || !region) return navigate(finalUrl);
            const total=nextPage.dataset.contextResultTotal;
            if (!/^\d+$/.test(total||'')) throw new Error('Invalid count');
            try {
            document.dispatchEvent(new CustomEvent('mskba:catalog-results-replacing',{detail:{page}}));
            history.pushState({mskbaCatalogFilters:true},'',finalUrl.href);
            usedAjax=true;
            syncToolbar(toolbar,nextPage);
            syncForms(forms,total);
            syncNav(nextPage,forms);
            const heading=document.getElementById(page.getAttribute('aria-labelledby'));
            const nextHeading=next.getElementById(page.getAttribute('aria-labelledby'));
            if (heading && nextHeading) heading.textContent=nextHeading.textContent;
            document.title=next.title;
            // Keep the server's canonical/robots decisions, not a client rule.
            for (const selector of ['link[rel="canonical"]','meta[name="robots"]','meta[name="description"]']) {
                const old=document.head.querySelector(selector), fresh=next.head.querySelector(selector);
                if (old && fresh) old.replaceWith(fresh);
                else if (fresh) document.head.append(fresh);
                else old?.remove();
            }
            page.dataset.contextResultTotal=total;
            for (const attr of ['data-next-page','data-venue-infinite-catalog']) {
                if (nextPage.hasAttribute(attr)) page.setAttribute(attr,nextPage.getAttribute(attr));
                else page.removeAttribute(attr);
            }
            syncResults(nextRegion);
            document.dispatchEvent(new CustomEvent('mskba:catalog-results-updated',{detail:{page,total}}));
            return {count:total,filters:nextStrip};
            } catch {
                return navigate(finalUrl);
            }
        } finally {
            if (activeRequest===controller) activeRequest=null;
        }
    }

    mountActiveFilters(strip,{apply});
    // A real GET history entry is reproducible and has no stale moved mobile
    // forms, map objects, or pending removal timers after browser back/forward.
    window.addEventListener('popstate',()=>{
        if (usedAjax || activeRequest) {
            activeRequest?.abort();
            location.reload();
        }
    });
    strip.addEventListener('mskba:active-filters-settled',()=>{
        document.dispatchEvent(new CustomEvent('mskba:catalog-filter-count-updated'));
    });
}
