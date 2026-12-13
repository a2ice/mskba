import { reconcileSlotPrices } from './schedule-studio/price-change.js';
import {sectionActivationLine,visibleContentBottom,activeSectionAt,isDocumentEnd} from '../../../js/components/section-scrollspy.js';
import { displayClock } from './venue-time-label.js';
import { renderVenueMapInfoCard } from '../../../js/components/venue-map-info-card.js';
import { stageEventPreviewIntent } from './schedule-studio/event-context.js';
import { groupDayBookingSlots } from './venue-day-booking-groups.js';
import { loadCalendarDays, readCachedCalendarDay, rememberPublicCalendarDay, invalidateCalendarCache } from './schedule-studio/public-projection.js';
import { studioWindow, initialCalendarWindow } from './schedule-studio/calendar.js';
import { mountDayDialogGrid } from './schedule-studio/day-dialog-grid.js';
import { initPublicScheduleOverview } from './schedule-studio/public-overview.js';
import { mountExternalClaimDialog } from './schedule-studio/external-claim-dialog.js';
import { mountInquiryDrawer } from './schedule-studio/inquiry-drawer.js';
import { inquiryPayload, sameOriginUrl } from './schedule-studio/inquiry-selection.js';
initPublicScheduleOverview();
export { mountVenueDayBooking };

/* Venue gallery, accessible local dialogs and attendance controls.
 * The gallery is static before hydration and respects reduced motion. */
document.querySelectorAll('[data-venue-gallery]').forEach(gallery => {
    const slides = [...gallery.querySelectorAll('[data-gallery-slide]')];
    const thumbs = [...gallery.querySelectorAll('[data-gallery-thumb]')];
    if (slides.length < 2) return;
    let active = 0;
    let interval = null;
    const reduced = window.matchMedia('(prefers-reduced-motion: reduce)');
    function show(index) {
        active = (index + slides.length) % slides.length;
        slides.forEach((img, i) => {
            img.classList.toggle('is-active', i === active);
            img.setAttribute('aria-hidden', String(i !== active));
        });
        thumbs.forEach((btn, i) => {
            btn.classList.toggle('is-active', i === active);
            btn.setAttribute('aria-pressed', String(i === active));
        });
    }
    function stop() { if (interval) clearInterval(interval); interval = null; }
    function start() {
        stop();
        if (!reduced.matches && !document.hidden) interval = setInterval(() => show(active + 1), 5500);
    }
    thumbs.forEach(btn => btn.addEventListener('click', () => {
        show(Number(btn.dataset.galleryThumb)); start();
    }));
    const stage = gallery.querySelector('.app-venue-gallery__stage');
    if (stage) {
        stage.style.touchAction = 'pan-y';
        stage.tabIndex = 0;
        stage.setAttribute('aria-label', 'Фотографии площадки: листайте влево или вправо');
        let pointer = null;
        stage.querySelectorAll('img[data-gallery-slide]').forEach(img => {img.draggable = false;});
        stage.addEventListener('pointerdown', event => {
            if (!event.isPrimary || event.button !== 0 || event.target.closest('[data-gallery-thumb]')) return;
            pointer = {id:event.pointerId,x:event.clientX,y:event.clientY};
            stop();
        });
        stage.addEventListener('pointerup', event => {
            if (!pointer || pointer.id !== event.pointerId) return;
            const dx = event.clientX - pointer.x;
            const dy = event.clientY - pointer.y;
            pointer = null;
            if (Math.abs(dx) > 45 && Math.abs(dx) > Math.abs(dy) * 1.2) show(active + (dx < 0 ? 1 : -1));
            start();
        });
        stage.addEventListener('pointercancel', () => {pointer = null;start();});
        stage.addEventListener('keydown', event => {
            if (event.key !== 'ArrowLeft' && event.key !== 'ArrowRight') return;
            event.preventDefault();
            show(active + (event.key === 'ArrowRight' ? 1 : -1));
            start();
        });
    }

    gallery.addEventListener('mouseenter', stop);
    gallery.addEventListener('mouseleave', start);
    gallery.addEventListener('focusin', stop);
    gallery.addEventListener('focusout', event => {
        if (!gallery.contains(event.relatedTarget)) start();
    });
    document.addEventListener('visibilitychange', start);
    reduced.addEventListener('change', start);
    start();
});

// Follow scroll position and keep hash targets visible below the sticky bars.
const sectionNav = document.querySelector('[data-venue-section-nav]');
if (sectionNav) {
    const links = [...sectionNav.querySelectorAll('a[href^="#"]')];
    const sections = links.map(link => document.getElementById(link.hash.slice(1)));
    let scheduled = false;

    // The navigation itself is the source of truth: unlike header heights,
    // its bottom edge follows both sticky layers during hide/reveal animation.
    function navOffset() {
        return Math.max(0, sectionNav.getBoundingClientRect().bottom);
    }

    function refreshNavHeight() {
        document.documentElement.style.setProperty(
            '--app-venue-nav-height', Math.ceil(sectionNav.getBoundingClientRect().height) + 'px',
        );
        scheduleActiveUpdate();
    }

    function updateActiveSection() {
        scheduled = false;
        const threshold = sectionActivationLine(navOffset(), visibleContentBottom(window, document));
        const active = activeSectionAt(sections, threshold, isDocumentEnd(window, document));
        links.forEach((link, index) => {
            if (sections[index] === active) link.setAttribute('aria-current', 'location');
            else link.removeAttribute('aria-current');
        });
        const activeLink = links[sections.indexOf(active)];
        if (activeLink && sectionNav.scrollWidth > sectionNav.clientWidth) {
            const left = activeLink.offsetLeft;
            const right = left + activeLink.offsetWidth;
            if (left < sectionNav.scrollLeft || right > sectionNav.scrollLeft + sectionNav.clientWidth) {
                sectionNav.scrollTo({ left: Math.max(0, left - 12), behavior: 'auto' });
            }
        }
    }

    function scheduleActiveUpdate() {
        if (scheduled) return;
        scheduled = true;
        window.requestAnimationFrame(updateActiveSection);
    }

    links.forEach(link => link.addEventListener('click', () => {
        links.forEach(other => other.removeAttribute('aria-current'));
        link.setAttribute('aria-current', 'location');
    }));
    window.addEventListener('scroll', scheduleActiveUpdate, { passive: true });
    window.addEventListener('resize', refreshNavHeight, { passive: true });
    window.addEventListener('hashchange', scheduleActiveUpdate);
    window.addEventListener('mskba:venue-interest:visibility', scheduleActiveUpdate);
    let activeTransitionFrame = null;
    window.addEventListener('mskba:header-visibility', () => {
        const deadline = performance.now() + 340;
        if (activeTransitionFrame !== null) cancelAnimationFrame(activeTransitionFrame);
        const followNavigation = () => {
            scheduleActiveUpdate();
            activeTransitionFrame = performance.now() < deadline
                ? requestAnimationFrame(followNavigation)
                : null;
        };
        activeTransitionFrame = requestAnimationFrame(followNavigation);
    });
    if (typeof ResizeObserver !== 'undefined') new ResizeObserver(refreshNavHeight).observe(sectionNav);
    refreshNavHeight();
}

// All venue maps, including PageBuilder catalog cards, are handled by
// the shared venue-map-dialog.js module imported by app.js.
const playersDialog = document.querySelector('[data-venue-interests-dialog]');
const playersList = playersDialog || document.querySelector('[data-venue-interest-group-users]');
const playerDetailsDialog = document.querySelector('[data-venue-player-details-dialog]');
const slotDialog = document.querySelector('[data-venue-slot-dialog]');
const createEventDialog = document.querySelector('[data-venue-create-event-dialog]');
const nearbyCriteriaDialog = document.querySelector('[data-venue-nearby-criteria-dialog]');
for (const dialog of [playersDialog, playerDetailsDialog, slotDialog, createEventDialog]) {
    if (!dialog) continue;
    dialog.querySelectorAll('[data-venue-overlay-close]').forEach(button =>
        button.addEventListener('click', () => dialog.close()));
    dialog.addEventListener('click', event => {
        if (event.target === dialog) dialog.close();
    });
}
document.addEventListener('click', event => {
    if (event.target.closest?.('[data-venue-interests-open]')) playersDialog?.showModal();
});
document.querySelector('[data-venue-nearby-criteria-open]')?.addEventListener('click', () => nearbyCriteriaDialog?.showModal());
if (nearbyCriteriaDialog) {
    nearbyCriteriaDialog.querySelector('[data-venue-overlay-close]')
        ?.addEventListener('click', () => nearbyCriteriaDialog.close());
    let downOnBackdrop = false;
    nearbyCriteriaDialog.addEventListener('pointerdown', event => {
        downOnBackdrop = event.target === nearbyCriteriaDialog;
    });
    nearbyCriteriaDialog.addEventListener('pointerup', event => {
        if (downOnBackdrop && event.target === nearbyCriteriaDialog) nearbyCriteriaDialog.close();
        downOnBackdrop = false;
    });
    nearbyCriteriaDialog.addEventListener('pointercancel', () => { downOnBackdrop = false; });
}
playersList?.addEventListener('click', event => {
    const button = event.target.closest?.('[data-venue-player-details-open]');
    if (!button || !playerDetailsDialog) return;
    const template = button.closest('.app-venue-interests-dialog__player')
        ?.querySelector('template[data-venue-player-template]');
    const content = playerDetailsDialog.querySelector('[data-venue-player-details-body]');
    if (!template || !content) return;
    content.replaceChildren(template.content.cloneNode(true));
    playerDetailsDialog.showModal();
});
playerDetailsDialog?.addEventListener('close', () => {
    playerDetailsDialog.querySelector('[data-venue-player-details-body]')?.replaceChildren();
});
document.querySelector('[data-venue-create-event-open]')?.addEventListener('click', () => createEventDialog?.showModal());

// Occupied time is always clickable, but private bookings reveal no event
// details. Joining is offered only when the server marks a public event open.
document.querySelectorAll('[data-venue-slot-open]').forEach(button => {
    button.addEventListener('click', () => {
        if (!slotDialog) return;
        const eventUrl = button.dataset.eventUrl || '';
        const joinUrl = button.dataset.eventJoinUrl || '';
        const joinState = button.dataset.joinState || 'unavailable';
        const canJoin = button.dataset.canJoin === 'true' && !!eventUrl && !!joinUrl;
        const canRespondTentative = button.dataset.canRespondTentative === 'true' && !!eventUrl && !!joinUrl;
        const eventLink = slotDialog.querySelector('[data-venue-slot-event-link]');
        const joinForm = slotDialog.querySelector('[data-venue-slot-join-form]');
        const tentativeForm = slotDialog.querySelector('[data-venue-slot-tentative-form]');
        const guestLink = slotDialog.querySelector('[data-venue-slot-guest-link]');
        const hasEvent = button.dataset.hasEvent === 'true' || !!eventUrl;

        slotDialog.querySelector('[data-venue-slot-title]').textContent =
            hasEvent ? (eventUrl ? (button.dataset.eventTitle || button.dataset.eventType || 'Мероприятие') : 'Мероприятие по приглашению') : 'Занятое время';
        slotDialog.querySelector('[data-venue-slot-time]').textContent =
            [button.dataset.slotDay, button.dataset.slotTime].filter(Boolean).join(' · ');
        const messages = {
            unavailable: 'Детали этой брони не опубликованы. Присоединение недоступно.',
            ended: 'Мероприятие уже завершилось. Изменить участие нельзя.',
            organizer: 'Ты организатор этого мероприятия. Управлять им можно на странице мероприятия.',
            joined: 'Ты уже участвуешь в мероприятии.',
            full: 'Все места заняты. Можно ответить «Думаю», но это не резервирует место.',
            reconfirm: 'Условия мероприятия изменились. Нужно подтвердить участие повторно.',
            open: 'Набор участников открыт.',
        };
        slotDialog.querySelector('[data-venue-slot-message]').textContent =
            joinState === 'full' && !tentativeForm
                ? 'Все места заняты. После входа можно ответить «Думаю», но это не резервирует место.'
                : (messages[joinState] || messages.unavailable);

        if (eventLink) {
            eventLink.hidden = !hasEvent;
            if (hasEvent) eventLink.href = eventUrl;
            else eventLink.removeAttribute('href');
        }
        if (joinForm) {
            joinForm.hidden = !canJoin;
            if (canJoin) joinForm.action = joinUrl;
            else joinForm.removeAttribute('action');
            const methodField = joinForm.querySelector('[data-venue-slot-join-method]');
            if (methodField) methodField.value = button.dataset.eventJoinMethod === 'POST'
                ? 'POST' : 'PATCH';
            const joinLabel = joinForm.querySelector('[data-venue-slot-join-label]');
            if (joinLabel) joinLabel.textContent = joinState === 'reconfirm'
                ? 'Подтвердить участие' : 'Присоединиться';
        }
        if (tentativeForm) {
            tentativeForm.hidden = !canRespondTentative;
            if (canRespondTentative) tentativeForm.action = joinUrl;
            else tentativeForm.removeAttribute('action');
        }
        if (guestLink) {
            // The public event page cannot capture guest "Думаю" responses
            // for a full event, so avoid an action that leads to a dead end.
            guestLink.hidden = !canJoin;
            if (canJoin) {
                guestLink.href = eventUrl;
                guestLink.textContent = 'Присоединиться';
            } else guestLink.removeAttribute('href');
        }
        slotDialog.showModal();
    });
});

// Follow the actual sticky navigation rather than a hard-coded height:
// navigation can wrap and theme/header dimensions can change independently.
const venueSidebar = document.querySelector('.app-venue-page__side-stack') || document.querySelector('.app-venue-page__aside');
const venueAnchors = document.querySelector('.app-venue-page__anchors');
if (venueSidebar && venueAnchors) {
    let pending = false;
    const updateSidebarPosition = () => {
        pending = false;
        if (!venueSidebar.getClientRects().length) return;
        const navBottom = venueAnchors.getBoundingClientRect().bottom;
        const contextBottom = document.querySelector('.app-context-bar')?.getBoundingClientRect().bottom || 0;
        const headerBottom = document.querySelector('.site-header')?.getBoundingClientRect().bottom || 0;
        const fixedHeaderBottom = Math.max(contextBottom, headerBottom, 0);
        const top = Math.ceil(Math.max(navBottom, fixedHeaderBottom) + 15);
        venueSidebar.style.setProperty('--venue-sidebar-sticky-top', top + 'px');
        const availableHeight = (window.visualViewport?.height || window.innerHeight) - top - 15;
        venueSidebar.classList.toggle('is-sticky-fit', venueSidebar.offsetHeight <= availableHeight);
        venueAnchors.closest('.app-venue-page')?.style.setProperty('--app-venue-nav-height', venueAnchors.offsetHeight + 'px');
        venueAnchors.classList.toggle('is-stuck',
            Math.abs(venueAnchors.getBoundingClientRect().top - fixedHeaderBottom) <= 2
            && window.scrollY > 0);
    };
    const scheduleSidebarUpdate = () => {
        if (pending) return;
        pending = true;
        window.requestAnimationFrame(updateSidebarPosition);
    };
    // Header and breadcrumbs animate even without a scroll event (top-edge hover).
    // Re-read their real bottom edge during the 280ms transition so the venue
    // sidebar never crosses the horizontal anchors while either bar is moving.
    let headerAnimationFrame = null;
    window.addEventListener('mskba:header-visibility', () => {
        const deadline = performance.now() + 340;
        if (headerAnimationFrame !== null) cancelAnimationFrame(headerAnimationFrame);

        const followHeader = () => {
            scheduleSidebarUpdate();
            headerAnimationFrame = performance.now() < deadline
                ? requestAnimationFrame(followHeader)
                : null;
        };
        headerAnimationFrame = requestAnimationFrame(followHeader);
    });
    window.addEventListener('scroll', scheduleSidebarUpdate, { passive: true });
    window.addEventListener('resize', scheduleSidebarUpdate);
    if ('ResizeObserver' in window) {
        const observer = new ResizeObserver(scheduleSidebarUpdate);
        observer.observe(venueAnchors);
        observer.observe(venueSidebar);
    }
    window.visualViewport?.addEventListener('resize', scheduleSidebarUpdate);
    scheduleSidebarUpdate();
}

// A guest opening the subscription wizard from the audience modal should
// close the audience first. Subscribed users navigate directly to their account.
document.addEventListener('click', event => {
    const button = event.target.closest?.('[data-venue-interest-action]');
    if (button && playersDialog?.open) playersDialog.close();
}, true);


// Read-only daily availability with a contiguous selection that proceeds
// through MSKBA's existing quote/request flow. A server-wide five-minute
// FindSport cooldown is enforced by the API, never by this browser code.
const dayBookingDialog = document.querySelector('[data-venue-day-dialog]');
if (dayBookingDialog && !('eventRentalPricePreview' in dayBookingDialog.dataset)) mountVenueDayBooking(dayBookingDialog);

function mountVenueDayBooking(dayBookingDialog, {previewOnly = false} = {}) {
    const inlineHost = !previewOnly && document.querySelector('[data-venue-inline-calendar-host] [data-schedule-overview-host]');
    const inline = !!inlineHost;
    if(inline){
        inlineHost.replaceChildren(dayBookingDialog);
        dayBookingDialog.setAttribute('data-venue-inline-calendar','');
        dayBookingDialog.setAttribute('role','region');
        dayBookingDialog.setAttribute('open','');
    }
    const status = dayBookingDialog.querySelector('[data-venue-day-status]');
    const heading = dayBookingDialog.querySelector('[data-venue-day-title]');
    const grid = dayBookingDialog.querySelector('[data-venue-day-slots]');
    const studioOnly=grid.dataset.scheduleStudio==='1';
    if(studioOnly)dayBookingDialog.classList.add('has-studio-calendar');
    const eventInfoDialog = previewOnly ? null : document.querySelector('[data-venue-day-event-dialog]');
    const form = dayBookingDialog.querySelector('[data-venue-day-booking-form]');
    const bookingButton = dayBookingDialog.querySelector('[data-venue-day-book]');
    const eventFreeRental = dayBookingDialog.dataset.eventFree === '1';
    const inquiryDrawer = !previewOnly&&!eventFreeRental ? mountInquiryDrawer(dayBookingDialog,form,bookingButton) : null;
    const defaultBookingLabel = bookingButton.textContent.trim();
    const summary = dayBookingDialog.querySelector('[data-venue-day-summary]');
    const minimum = dayBookingDialog.querySelector('[data-venue-day-minimum]');
    const dateButtons = Array.from(dayBookingDialog.querySelectorAll('[data-venue-day-date]'));
    const dateValues = dateButtons.map(button => button.dataset.venueDayDate);
    const dateNav = Array.from(dayBookingDialog.querySelectorAll('[data-venue-day-nav]'));
    let activeDate = null, alignPreference = false;
    let rentalSearch = null, initialRentalTime = "";
    let eventRentalCourts=[];
    try{eventRentalCourts=JSON.parse(dayBookingDialog.dataset.eventRentalCourts||'[]');}catch{}
    const eventRentalContext=Array.isArray(eventRentalCourts)&&eventRentalCourts.length>0;
    const fullRentalToolbar=()=>!!rentalSearch||eventRentalContext;
    const searchHeader = dayBookingDialog.querySelector('[data-rental-result-header]');
    const searchNote = dayBookingDialog.querySelector('[data-rental-result-note]');
    const searchCourts = dayBookingDialog.querySelector('[data-rental-result-courts]');
    const searchBack = dayBookingDialog.querySelector('[data-rental-result-back]');
    const calendar = dayBookingDialog.querySelector('[data-venue-day-dates]');
    // The original preference is a marker, not a navigation restriction.
    const visibleDates = () => dateValues;
    const extraDate = dayBookingDialog.querySelector('[data-venue-extra-date]');
    const extraDateLabel = dayBookingDialog.querySelector('[data-venue-extra-date-label]');
    let calendarMaxDates={};
    try{calendarMaxDates=JSON.parse(dayBookingDialog.dataset.calendarMaxDates||'{}');}catch{}
    function allowedDate(date) {
        if (dateValues.includes(date)) return true;
        if (!extraDate || extraDateLabel?.hidden || typeof date !== 'string' || !/^\d{4}-\d{2}-\d{2}$/.test(date)) return false;
        const timestamp = Date.parse(date+'T00:00:00Z');
        return Number.isFinite(timestamp) && new Date(timestamp).toISOString().slice(0,10) === date
            && date >= extraDate.min && date <= extraDate.max;
    }
    const isPreferredDate = date => !!rentalSearch
        && date >= rentalSearch.criteria.from && date <= rentalSearch.criteria.to;
    function markPreferredDates() {
        const preferred = dateValues.filter(isPreferredDate);
        calendar?.classList.toggle('has-rental-preference', preferred.length > 0);
        dateButtons.forEach(button => {
            const item = button.parentElement;
            const index = preferred.indexOf(button.dataset.venueDayDate);
            if (index < 0) {
                if (item) delete item.dataset.rentalPreference;
                button.removeAttribute('aria-description');
                return;
            }
            if (item) item.dataset.rentalPreference = preferred.length === 1 ? 'single'
                : index === 0 ? 'first' : index === preferred.length - 1 ? 'last' : 'middle';
            button.setAttribute('aria-description', 'День исходного запроса аренды');
        });
    }
    function resetSearch() {
        rentalSearch = null; initialRentalTime = "";
        bookingButton.hidden = false;
        dayBookingDialog.classList.toggle('is-availability-view', false);
        dayBookingDialog.classList.toggle('is-rental-search', false);
        if (searchHeader) searchHeader.hidden = true;
        if (searchBack) searchBack.hidden = true;
        markPreferredDates();
        searchCourts?.replaceChildren();
    }
    const currency = new Intl.NumberFormat('ru-RU', {maximumFractionDigits: 2});
    let response = null;
    let selection = [];
    let scheduleGrid = null,studioRange=null,studioCourt=null,studioScroll=null,studioView="full";
    const clearScheduleGrid = () => {scheduleGrid?.dispose();scheduleGrid=null;};
    function setStudioView(view){
        const next=view==='day'?'day':'full';
        if(next===studioView)return;
        studioView=next;
        clearScheduleGrid();studioRange=null;studioScroll=null;
    }
    let loading = null, detailLoading = null;
    let previewSequence = 0, previewMinor = null;

    // Keep only the selected public schedule coordinates across an auth
    // redirect. Owner permissions are always re-fetched from the server.
    const bookingResumeKey = 'mskba:venue-booking-popup-resume';
    const claimResumeKey = 'mskba:external-claim-popup-resume';
    const claimEnabled = () => !previewOnly&&!eventFreeRental&&!rentalSearch?.readOnly&&!!form.dataset.externalClaimUrl;
    const privateClaims = () => claimEnabled()&&form.dataset.externalClaimViewer==='1';
    // Private browsing metadata is confined to this dialog and short-lived.
    // Authoritative detail, quote, and write paths still read the server.
    const privateCalendarCache=new Map();
    let priming=null;
    function clearPrivateCalendar(){
        priming?.controller.abort();priming=null;privateCalendarCache.clear();
    }
    window.addEventListener('pagehide',clearPrivateCalendar);
    window.addEventListener('mskba:auth:success',clearPrivateCalendar);
    document.addEventListener('mskba:venue-schedule-replaced',clearPrivateCalendar);
    function calendarContext(date,courtId=dayBookingDialog.dataset.courtId){
        return {dayUrl:dayBookingDialog.dataset.dayUrl,courtId,date,scope:'whole',pricePreviewOnly:previewOnly,timezone:dayBookingDialog.dataset.studioTimezone||null};
    }
    function primeCalendar(date){
        const context=calendarContext(date);
        const range=studioWindow(dateValues[0]||date,extraDate?.max||dateValues.at(-1)||date,date,null,31);
        const dateRange=initialCalendarWindow(range,date);
        const withClaims=privateClaims();
        const key=JSON.stringify([context,dateRange,withClaims]);
        if(priming?.key===key)return priming.promise;
        priming?.controller.abort();
        const controller=new AbortController();
        const entry={key,controller,promise:null};
        priming=entry;
        entry.promise=loadCalendarDays({...context,dateRange,signal:controller.signal,privateClaims:withClaims,privateCache:privateCalendarCache,priorityDate:date})
            .catch(()=>null).finally(()=>{if(priming===entry)priming=null;});
        return entry.promise;
    }

    let claimSelected=false;
    const claimDialog=claimEnabled()?mountExternalClaimDialog(dayBookingDialog,form):null;
    const readClaimResume=()=>{try{const p=JSON.parse(sessionStorage.getItem(claimResumeKey)||'null');if(p?.path===location.pathname&&Date.now()-p.savedAt<600000)return p;sessionStorage.removeItem(claimResumeKey);}catch{}return null;};
    function openClaim(payload){
        if(!claimEnabled()||!claimDialog)return;
        if(response?.viewer_authenticated!==true){
            try{sessionStorage.setItem(claimResumeKey,JSON.stringify({...payload,studioView,path:location.pathname,savedAt:Date.now()}));}catch{}
            window.dispatchEvent(new CustomEvent('mskba:auth:open',{detail:{mode:'login',stayOnPage:true}}));return;
        }
        claimDialog.open(payload,{venue:dayBookingDialog.dataset.venueName,court:dayBookingDialog.dataset.courtName});
    }
    const readBookingResume = () => {
        try {
            const raw = window.sessionStorage?.getItem(bookingResumeKey);
            if (!raw) return null;
            const saved = JSON.parse(raw);
            if (Date.now() - Number(saved.savedAt) > 10 * 60 * 1000
                || saved.path !== window.location.pathname) {
                window.sessionStorage.removeItem(bookingResumeKey);
                return null;
            }
            return saved;
        } catch { return null; }
    };
    const saveBookingResume = (slot) => {
        try {
            window.sessionStorage?.setItem(bookingResumeKey, JSON.stringify({
                path: window.location.pathname, date: activeDate, studioView,
                courtId: dayBookingDialog.dataset.courtId || null,
                startsAt: slot.starts_at,
                bookingKey: slot.booking_group?.key || null,
                savedAt: Date.now(),
            }));
        } catch { /* Session storage is optional. */ }
    };
    if (!previewOnly) window.addEventListener?.('mskba:auth:success', () => {
        if (readBookingResume()||readClaimResume()) window.location.reload();
        else if(dayBookingDialog.open&&activeDate)void showDay(activeDate);
    });

    const selectedIndexesAreContiguous = () => selection.every((index, i) =>
        i === 0 || (index === selection[i - 1] + 1
            && response?.slots[selection[i - 1]]?.ends_at === response?.slots[index]?.starts_at));
    const directInquiryEnabled = () => !previewOnly && !eventFreeRental && (!rentalSearch || (!rentalSearch.readOnly && typeof rentalSearch.inquirySlots === 'function')) && !!form.dataset.preRequestPrepareUrl && !!form.dataset.preRequestUrl;
    const slotUnverified = (data,slot) => data?.freshness_mode==='interval'
        ? slot?.stale!==false : !!data?.stale || ['failed','updating'].includes(data?.refresh_state);
    const canChooseSlot = slot => (!!slot?.selectable && (['available','requestable'].includes(slot.status) || (previewOnly && response?.price_preview_enabled && slot.status === 'unknown')) && !slotUnverified(response,slot)) || (directInquiryEnabled() && slot?.inquiry_allowed === true
        && ['available','requestable','unknown'].includes(slot.status));
    const explicitInquiry = () => directInquiryEnabled() && selection.some(index =>
        response?.slots[index]?.inquiry_allowed === true && (response.slots[index].status!=='available' || !response.slots[index].selectable || slotUnverified(response,response.slots[index])));
    function redrawSelection() {
        previewMinor = null;
        const priceOnly = previewOnly && typeof rentalSearch?.applyPrice === 'function';
        const step = response?.step_minutes ?? 30;
        const required = response?.minimum_minutes ?? 60;
        const duration = selection.length * step;
        const enough = duration >= required
            && duration <= (response?.maximum_minutes ?? 0)
            && selectedIndexesAreContiguous();
        const canBook = !rentalSearch?.readOnly && (priceOnly ? !!response?.price_preview_enabled : !!response?.booking_enabled) && enough;
        const requestOnly = directInquiryEnabled() && (!!response?.occupancy_requires_confirmation || explicitInquiry());
        bookingButton.textContent = priceOnly ? 'Применить цену и время' : requestOnly ? 'Уточнить аренду' : defaultBookingLabel;
        bookingButton.removeAttribute('formaction');
        bookingButton.disabled = !canBook || (!!response?.occupancy_requires_confirmation && !requestOnly && !priceOnly);
        grid.querySelectorAll('button[data-slot-index]').forEach(button => {
            const active = selection.includes(Number(button.dataset.slotIndex));
            button.classList.toggle('is-selected', active);
            button.setAttribute('aria-pressed', String(active));
        });
        scheduleGrid?.updateSelection(selection,{priceState:requestOnly?'inquiry':canBook&&!eventFreeRental?'checking':'estimate',free:eventFreeRental});
        if (selection.length === 0) {
            summary.textContent = requestOnly || priceOnly ? 'Выберите желаемое время' : 'Выберите свободные интервалы';
        } else {
            const start = response.slots[selection[0]];
            const end = response.slots[selection.at(-1)];
            summary.textContent = [displayClock(start.starts_at), '–', displayClock(end.ends_at), '·',
                duration, 'мин ·', requestOnly ? 'Занятость уточняется' : (canBook ? 'Рассчитываем стоимость…' : 'Выберите доступное время')].join(' ');
        }
        minimum.textContent = (priceOnly ? response?.price_preview_enabled : response?.booking_enabled)
            ? 'Минимум ' + required + ' мин · непрерывные слоты' + (requestOnly || priceOnly ? ' · время не резервируется' : '')
            : previewOnly ? 'Расписание для просмотра. Выбор интервала недоступен.' : 'Бронирование пока не включено для этого зала';
        if (canBook && (!response.occupancy_requires_confirmation || requestOnly || priceOnly)) {
            form.querySelector('[data-venue-day-court]').value = String(response.venue_court_id);
            form.querySelector('[data-venue-day-start]').value =
                response.date + 'T' + response.slots[selection[0]].starts_at;
            form.querySelector('[data-venue-day-duration]').value = String(duration);
            if (requestOnly) {
                ++previewSequence;
                bookingButton.disabled = !inquiryPayload(response,selection);
                return;
            }
            bookingButton.disabled = true;
            // The previous 'start' variable belonged to the summary's else block.
            // Use the selected slot from the current response; otherwise the
            // ReferenceError leaves the booking button disabled indefinitely.
            if (eventFreeRental) {
                summary.textContent = [displayClock(response.slots[selection[0]].starts_at), '–', displayClock(response.slots[selection.at(-1)].ends_at), '·', duration, 'мин · Бесплатно'].join(' ');
                scheduleGrid?.updatePrice({totalMinor:0,priceState:'confirmed',status:'Бесплатная аренда'});
                bookingButton.disabled = false;
            } else void previewSelection(
                response.date, response.slots[selection[0]].starts_at, duration, selection.join(','),
            );
        } else {
            ++previewSequence;
        }
    }

    form.addEventListener('submit', event => {
        if (previewOnly) {
            event.preventDefault();
            if (!bookingButton.disabled && Number.isSafeInteger(previewMinor) && previewMinor >= 0 && rentalSearch?.applyPrice) {
                rentalSearch.applyPrice(previewMinor, {
                    venue_court_id:response.venue_court_id,
                    starts_at:response.date+'T'+response.slots[selection[0]].starts_at,
                    duration_minutes:selection.length*response.step_minutes,
                });
                close();
            }
            return;
        }
        if (claimSelected || bookingButton.disabled || inquiryDrawer?.isOpen()) {event.preventDefault();return;}
        if (!directInquiryEnabled() || (!response?.occupancy_requires_confirmation && !explicitInquiry())) return;
        event.preventDefault();
        const payload=inquiryPayload(response,selection);
        if(!payload)return;
        if(inquiryDrawer?.open(payload,response.date+' · '+summary.textContent))return;
        // Full-page fallback is a GET; no question or mutation in the URL.
        const url=sameOriginUrl(form.dataset.preRequestPrepareUrl,window.location.href);
        if(!url)return;
        for(const [key,value] of Object.entries(payload))url.searchParams.set(key,value);
        window.location.assign(url.href);
    });

    // The selected range is priced as one rental: fixed commissions are charged
    // once, and duration-dependent tariff rules apply to the whole range.
    async function previewSelection(date, startsAt, duration, selectedKey) {
        const sequence = ++previewSequence;
        try {
            const url = new URL(dayBookingDialog.dataset.dayUrl, window.location.href);
            url.searchParams.set('date', date);
            url.searchParams.set('venue_court_id', String(response.venue_court_id));
            url.searchParams.set('preview_start', startsAt);
            url.searchParams.set('preview_duration_minutes', String(duration));
            if (previewOnly) url.searchParams.set('price_preview_only', '1');
            const result = await fetch(url, {
                credentials: 'same-origin',
                headers: {'Accept': 'application/json'},
                cache: 'no-store',
            });
            const data = await result.json();
            if (!result.ok || !data.price_preview) {
                throw new Error(data.message || 'Не удалось рассчитать стоимость');
            }
            if (sequence !== previewSequence || !dayBookingDialog.open
                || selection.join(',') !== selectedKey) return;
            const confirmedTotal = data.price_preview.total_minor;
            if (!Number.isSafeInteger(confirmedTotal) || confirmedTotal < 0) throw new Error('Стоимость недоступна');
            if (previewOnly) {
                const amount = confirmedTotal;
                if (!Number.isSafeInteger(amount) || amount < 0 || (data.currency && data.currency !== 'RUB')) throw new Error('Стоимость недоступна в рублях');
                previewMinor = amount;
            }
            summary.textContent = [displayClock(startsAt), '–', displayClock(response.slots[selection.at(-1)].ends_at), '·',
                duration, 'мин ·', currency.format(data.price_preview.total_minor / 100), '₽'].join(' ');
            if (data.price_preview.personal_discount) {
                const original = document.createElement('del');
                original.textContent = currency.format(data.price_preview.personal_discount.original_amount_minor / 100) + ' ₽';
                const reason = document.createElement('span');
                reason.textContent = ' Специальные условия';
                reason.title = data.price_preview.personal_discount.reason;
                summary.prepend(original, document.createTextNode(' '));
                summary.append(reason);
            }
            const previousTotal=selection.map(index=>response.slots[index]?.price_minor);
            const estimate=previousTotal.every(value=>Number.isSafeInteger(value)&&value>=0)?previousTotal.reduce((a,b)=>a+b,0):null;
            const update=reconcileSlotPrices(response.slots, data.slots??[], selection);
            if(update.changed.length){
                response={...response,slots:update.slots};
                scheduleGrid?.reconcilePrices(response);
                for(const button of grid.querySelectorAll('button[data-slot-index]')){
                    const slot=response.slots[Number(button.dataset.slotIndex)];
                    if(!update.changed.includes(slot?.starts_at))continue;
                    button.classList.add('is-price-changed');
                    button.title='Цена изменилась: '+currency.format(slot.previous_price_minor/100)+' → '+currency.format(slot.price_minor/100)+' ₽';
                    const price=button.querySelector('small');
                    if(price)price.textContent=currency.format(slot.price_minor/100)+' ₽ · цена изменилась';
                }
            }
            const priceChanged=update.changed.length>0||selection.some(index=>response.slots[index]?.previous_price_minor!=null);
            const originalAmounts=selection.map(index=>response.slots[index]?.previous_price_minor??response.slots[index]?.price_minor);
            const previousTotalMinor=originalAmounts.every(value=>Number.isSafeInteger(value)&&value>=0)?originalAmounts.reduce((a,b)=>a+b,0):null;
            const totalAdjusted=!priceChanged&&estimate!==null&&estimate!==confirmedTotal;
            if(priceChanged&&!scheduleGrid)summary.append(document.createTextNode(' · Внимание, цена изменилась'));
            scheduleGrid?.updatePrice({totalMinor:confirmedTotal,priceState:'confirmed',priceChanged,totalAdjusted,previousTotalMinor,status:data.occupancy_requires_confirmation||selection.some(index=>{const old=response.slots[index];return (data.slots?.find(slot=>slot.starts_at===old?.starts_at)??old)?.status!=='available';})?'Занятость требует уточнения':previewOnly?'Предварительный расчёт, время не резервируется':'Доступность проверена'});
            bookingButton.disabled = false;
        } catch (error) {
            if (sequence !== previewSequence || !dayBookingDialog.open) return;
            summary.textContent = error.message || 'Стоимость недоступна';
            scheduleGrid?.updatePrice({priceState:'error',status:'Доступность интервала не подтверждена'});
            bookingButton.disabled = true;
        }
    }

    // Update the clicked card after its on-demand five-minute refresh.
    function updateDayOccupancy(date, slots, requestOnly = false, occupancySummary = null) {
        const cards = [
            document.querySelector('[data-venue-schedule-court="' + dayBookingDialog.dataset.courtId
                + '"] [data-venue-day-entry][data-day-date="' + date + '"]'),
            dateButtons.find(button => button.dataset.venueDayDate === date)?.parentElement,
        ];
        const known = slots.filter(slot =>
            slot.status === 'available' || slot.status === 'booked' || slot.status === 'requestable');
        const binaryAvailability = occupancySummary?.kind === 'unavailable';
        const percentage = binaryAvailability ? occupancySummary.percent : (known.length
            ? Math.round(100 * known.filter(slot => slot.status === 'booked').length / known.length)
            : null);
        for (const card of cards) {
            const track = card?.querySelector('[data-day-occupancy]');
            const booked = card?.querySelector('[data-day-occupancy-booked]');
            if (!track || !booked) continue;
            track.classList.toggle('is-unknown', percentage === null);
            track.classList.toggle('is-request-only', requestOnly);
            const label = binaryAvailability
                ? (percentage === null ? 'Нет данных о доступности' : 'Недоступно ' + percentage + '% интервалов с известным тарифом' + (requestOnly ? ' (остальная занятость уточняется)' : ''))
                : (requestOnly ? (percentage === null ? 'Занятость уточняется' : 'Занято ' + percentage + '% (остальная занятость уточняется)') : percentage === null
                ? 'Нет данных о занятости' : 'Занято ' + percentage + '%');
            track.setAttribute('aria-label', label);
            track.title = label;
            booked.style.width = (percentage ?? 0) + '%';
        }
    }

    function filterDayData(data) {
        if (rentalSearch) {
            const eligible = new Set(rentalSearch.eligibleSlots(data));
            const inquiry = new Set(directInquiryEnabled() ? rentalSearch.inquirySlots(data) : []);

            data = {...data,slots:rentalSearch.filterSlots(data).map(slot => {
                const inquiry_allowed = inquiry.has(slot) && slot.inquiry_allowed === true;
                if ((slot.status === 'unknown' && !(previewOnly && data.price_preview_enabled && slot.selectable === true && eligible.has(slot) && !slotUnverified(data,slot))) || (slotUnverified(data,slot) && ['available','requestable'].includes(slot.status))) {
                    return {...slot,status:'unknown',selectable:false,inquiry_allowed,
                        price_minor:slotUnverified(data,slot)?null:slot.price_minor};
                }
                if (slot.status === 'unavailable') return {...slot,selectable:false,inquiry_allowed:false,price_minor:null};
                return {...slot,inquiry_allowed,selectable:!rentalSearch.readOnly&&slot.selectable===true&&(eligible.has(slot)||inquiry.has(slot))};
            })};
        }
        if (eventFreeRental) {
            const fresh = data.freshness_mode==='interval' ? data.slots.some(slot=>!slotUnverified(data,slot)) : !data.stale && !['failed','updating'].includes(data.refresh_state);
            data = {...data, booking_enabled: fresh, slots:data.slots.map(slot => ({
                ...slot,
                selectable: fresh && !slotUnverified(data,slot) && slot.status === 'available' && slot.future === true,
                price_minor: slot.status === 'available' ? 0 : slot.price_minor,
            }))};
        }
        return data;
    }

    function renderSlots(data,{preserve=false,compact=false,initialDays=null}={}) {
        data=filterDayData(data);
        if(preserve)scheduleGrid.replaceDay(data);else clearScheduleGrid();
        response = data;
        selection = [];
        if(preserve){for(const child of [...grid.children])if(!child.classList.contains('schedule-studio-day-host'))child.remove();}
        else grid.replaceChildren();
        grid.removeAttribute('aria-busy');
        const labels = {
            available: 'Свободно',
            requestable: 'Уточняется',
            booked: 'Занято',
            unavailable: 'Недоступно',
            unknown: 'Нет данных',
        };
        for (const group of (rentalSearch && !studioOnly ? rentalSearch.groupSlots(data.slots) : groupDayBookingSlots(data.slots))) {
            const slot = group.first;
            if (rentalSearch && slot.status === 'booked' && !slot.booking_group?.event?.public) {
                const busy = document.createElement('div');
                busy.className = 'app-venue-day-dialog__slot app-rental-search__busy';
                busy.dataset.slotStatus = 'booked';
                busy.setAttribute('role','img');
                busy.setAttribute('aria-label','Занято: '+displayClock(slot.starts_at)+'–'+displayClock(group.last.ends_at));
                if(studioOnly)busy.hidden=true;
                grid.appendChild(busy);
                continue;
            }
            if (rentalSearch && !previewOnly && !rentalSearch.readOnly && ['available','requestable'].includes(slot.status) && !canChooseSlot(slot)) continue;
            const eventInfo = slot.booking_group?.event || null;
            const cell = document.createElement('button');
            cell.type = 'button';
            cell.className = 'app-venue-day-dialog__slot';
            if (canChooseSlot(slot) && !rentalSearch?.readOnly) cell.dataset.slotIndex = String(group.firstIndex);
            if (group.count > 1) cell.classList.add('is-booking-group');
            if (eventInfo) cell.classList.add('has-attached-event');
            if (slot.status === 'booked') cell.classList.add('has-booking-details');
            cell.dataset.bookingStartsAt = slot.starts_at;
            if (slot.booking_group?.key) cell.dataset.bookingKey = slot.booking_group.key;
            if (eventInfo?.public) cell.classList.add('is-public-event');
            cell.dataset.slotStatus = slot.status;
            // Occupied slots are informational, even when there is no event.
            // Only available slots remain selectable for a new reservation.
            cell.disabled = !!rentalSearch?.readOnly || (!canChooseSlot(slot) && slot.status !== 'booked');
            cell.setAttribute('aria-pressed', 'false');
            const times = document.createElement('strong');
            times.textContent = displayClock(slot.starts_at) + '–' + displayClock(group.last.ends_at);
            const state = document.createElement('span');
            const marker = slot.booking_group
                ? ' (m' + (slot.booking_group.has_event ? ', e' : '') + ')' : '';
            state.textContent = (labels[slot.status] || 'Неизвестно') + marker;
            const price = document.createElement('small');
            price.textContent = group.count > 1
                ? (group.count * data.step_minutes) + ' мин'
                : slot.price_minor === null
                    ? 'Цена не указана'
                    : currency.format(slot.price_minor / 100) + ' ₽';
            if (group.count === 1 && slot.price_minor !== null) {
                price.title = 'Цена одного интервала с комиссиями. Итог для нескольких интервалов рассчитывается отдельно.';
            }
            if (slot.status === 'booked') {
                const hasEvent = !!eventInfo;
                const isPublic = eventInfo?.public === true;
                const eventLabel = !hasEvent ? 'Сведения о занятости'
                    : (isPublic ? (eventInfo.title || eventInfo.type || 'Мероприятие')
                        : 'Мероприятие по приглашению');
                cell.setAttribute('aria-label',
                    times.textContent + ' · ' + state.textContent + ' · ' + eventLabel + '. Открыть сведения');
                cell.addEventListener('click', () => {
                    if (!eventInfoDialog) return;
                    const info = (selector) => eventInfoDialog.querySelector(selector);
                    info('[data-venue-day-event-title]').textContent =
                        !hasEvent ? 'Занятое время'
                            : (isPublic ? (eventInfo.title || 'Мероприятие') : 'Мероприятие');
                    info('[data-venue-day-event-time]').textContent = times.textContent;
                    info('[data-venue-day-event-access]').textContent = hasEvent
                        ? (eventInfo.visibility || 'Подробности не опубликованы')
                        : (slot.booking_group ? 'Бронирование MSKBA' : 'Занято по расписанию площадки');
                    info('[data-venue-day-event-type]').textContent = hasEvent
                        ? (eventInfo.type || 'Не указан')
                        : (slot.booking_group ? 'Бронирование' : 'Занятый интервал');

                    const locationLinks = info('[data-event-location-links]');
                    const locationCard = info('[data-event-location-card]');
                    if (locationLinks && locationCard) {
                        locationLinks.hidden = true;
                        locationCard.hidden = true;
                        locationCard.replaceChildren();
                        for (const kind of ['venue','court']) {
                            const button = locationLinks.querySelector('[data-event-location="'+kind+'"]');
                            const card = isPublic ? eventInfo.location_cards?.[kind] : null;
                            const valid = card && typeof card.name === 'string' && card.name.trim()
                                && sameOriginUrl(card.url,window.location.href);
                            if (!button) continue;
                            button.hidden = !valid;
                            button.onclick = null;
                            if (!valid) continue;
                            locationLinks.hidden = false;
                            button.textContent = card.name;
                            button.onclick = () => {
                                locationCard.hidden = false;
                                locationCard.replaceChildren(renderVenueMapInfoCard(card,{
                                    compact:true,showBadge:false,onClose:()=>{
                                        locationCard.hidden = true;locationCard.replaceChildren();
                                        button.focus({preventScroll:true});
                                    },
                                }));
                                locationCard.querySelector('button')?.focus({preventScroll:true});
                            };
                        }
                    }
                    const description = info('[data-venue-day-event-description]');
                    description.textContent = isPublic ? (eventInfo.description || '') : '';
                    description.hidden = !isPublic || !eventInfo?.description;
                    const note = info('[data-venue-day-event-private-note]');
                    // Booking-only slots have their own permission-based
                    // actions below; do not repeat that no event is attached.
                    note.hidden = !hasEvent || isPublic;
                    note.textContent = 'Подробности доступны только приглашённым участникам.';
                    const bookingActions = info('[data-venue-day-booking-actions]');
                    const bookingStatus = info('[data-venue-day-booking-action-status]');
                    const createEvent = info('[data-venue-day-booking-create-event]');
                    const loginButton = info('[data-venue-day-booking-login]');
                    const requestUrl = slot.booking_group?.request_url || '';
                    const requesterLogin = slot.booking_group?.requester_login || '';
                    const requesterIsViewer = !!slot.booking_group?.requester_is_viewer;
                    const requestLink = info('[data-venue-day-booking-request-link]');
                    requestLink.hidden = !requestUrl;
                    if (requestUrl) requestLink.href = requestUrl;
                    else requestLink.removeAttribute('href');
                    const requesterRow = info('[data-venue-day-booking-requester-row]');
                    requesterRow.hidden = !requestUrl || !requesterLogin;
                    info('[data-venue-day-booking-requester]').textContent =
                        requesterRow.hidden ? '' : requesterLogin;
                    info('[data-venue-day-booking-self]').hidden =
                        requesterRow.hidden || !requesterIsViewer;
                    const createUrl = !hasEvent ? slot.booking_group?.create_event_url : null;
                    bookingActions.hidden = hasEvent || (!!requestUrl && !createUrl);
                    createEvent.hidden = !createUrl;
                    if (createUrl) createEvent.href = createUrl;
                    else createEvent.removeAttribute('href');
                    const guestBooking = !hasEvent && !!slot.booking_group
                        && data.viewer_authenticated === false;
                    if (loginButton) loginButton.hidden = !guestBooking;
                    if (!hasEvent) {
                        bookingStatus.textContent = createUrl
                            ? 'Вы можете создать мероприятие на основе этой брони.'
                            : (guestBooking
                                ? 'Для просмотра доступных действий авторизуйтесь.'
                                : 'Действия недоступны.');
                        if (guestBooking && loginButton) {
                            loginButton.onclick = () => {
                                saveBookingResume(slot);
                                eventInfoDialog.close();
                                window.dispatchEvent(new CustomEvent('mskba:auth:open', {
                                    detail: { mode: 'login', stayOnPage: true },
                                }));
                            };
                        }
                    }

                    info('[data-venue-day-event-status-row]').hidden = !isPublic;
                    info('[data-venue-day-event-status]').textContent =
                        isPublic ? (eventInfo.status || 'Не указан') : '';
                    info('[data-venue-day-event-count-row]').hidden = !isPublic;
                    info('[data-venue-day-event-count]').textContent = isPublic
                        ? String(eventInfo.confirmed_count ?? 0)
                            + (eventInfo.max_participants ? ' из ' + eventInfo.max_participants : '')
                            + ' · думают: ' + String(eventInfo.tentative_count ?? 0)
                        : '';
                    info('[data-venue-day-event-organizer-row]').hidden = !isPublic;
                    const organizerFallback = info('[data-venue-day-event-organizer-fallback]');
                    organizerFallback.hidden = !isPublic;
                    organizerFallback.textContent = isPublic ? (eventInfo.organizer_name || 'Организатор') : '';
                    const discussion = info('[data-venue-day-event-discussion]');
                    const discussionUrl = isPublic && eventInfo.participation?.state !== 'ended'
                        ? sameOriginUrl(eventInfo.discussion?.url,window.location.href) : null;
                    if(discussion){
                        discussion.hidden=!discussionUrl;
                        discussion.textContent=eventInfo?.discussion?.can_post?'Задать вопрос':'Обсуждение';
                        if(discussionUrl)discussion.href=discussionUrl.href;
                        else discussion.removeAttribute('href');
                        discussion.onclick=discussionUrl?event=>openEventContext(event,eventInfo.url,'discussion'):null;
                    }
                    const link = info('[data-venue-day-event-link]');
                    link.hidden = !isPublic || !eventInfo.url;
                    if (!link.hidden) link.href = eventInfo.url;
                    else link.removeAttribute('href');

                    // All join/tentative actions use existing, server-checked
                    // participation endpoints; never grant access based on UI.
                    const participation = isPublic ? eventInfo.participation : null;
                    const actionBox = info('[data-venue-day-event-participation]');
                    actionBox.hidden = !participation;
                    const joinState = participation?.state || 'unavailable';
                    const messages = {
                        unavailable: 'Запись на мероприятие недоступна.',
                        ended: 'Мероприятие уже завершено или набор закрыт.',
                        organizer: 'Вы организатор. Управление доступно на странице мероприятия.',
                        joined: 'Вы уже участвуете в мероприятии.',
                        full: 'Все места заняты. Можно ответить «Думаю», но это не бронирует место.',
                        reconfirm: 'Условия изменились. Требуется повторное подтверждение участия.',
                        open: 'Набор участников открыт.',
                    };
                    const guestCannotRespondTentative = joinState === 'full'
                        && !info('[data-venue-day-event-tentative-form]');
                    info('[data-venue-day-event-join-state]').textContent = participation
                        ? (guestCannotRespondTentative
                            ? 'Все места заняты. После входа можно ответить «Думаю», но это не резервирует место.'
                            : (messages[joinState] || messages.unavailable)) : '';

                    const joinForm = info('[data-venue-day-event-join-form]');
                    const tentativeForm = info('[data-venue-day-event-tentative-form]');
                    const guestLink = info('[data-venue-day-event-guest-join]');
                    const guestTentative = info('[data-venue-day-event-guest-tentative]');
                    if (joinForm) {
                        joinForm.hidden = !participation?.can_join || !participation?.join_url;
                        if (!joinForm.hidden) joinForm.action = participation.join_url;
                        else joinForm.removeAttribute('action');
                        const method = info('[data-venue-day-event-join-method]');
                        method.value = participation?.join_method === 'POST' ? 'POST' : 'PATCH';
                        info('[data-venue-day-event-join-label]').textContent =
                            joinState === 'reconfirm' ? 'Подтвердить участие' : 'Пойду';
                    }
                    if (tentativeForm) {
                        tentativeForm.hidden = !participation?.can_tentative || !participation?.join_url;
                        if (!tentativeForm.hidden) tentativeForm.action = participation.join_url;
                        else tentativeForm.removeAttribute('action');
                    }
                    for(const [action,allowed,intent] of [[guestLink,participation?.can_join,'confirmed'],[guestTentative,participation?.can_tentative,'tentative']]){
                        if(!action)continue;
                        const url=isPublic&&joinState!=='ended'&&allowed?sameOriginUrl(eventInfo.url,window.location.href):null;
                        action.hidden=!url;
                        if(url)action.href=eventInfo.url;
                        else action.removeAttribute('href');
                        action.onclick=url?event=>openEventContext(event,eventInfo.url,intent):null;
                    }
                    eventInfoDialog.showModal();
                    // Focus the real close control rather than the informational
                    // heading; retain keyboard focus for interactive elements.
                    eventInfoDialog.querySelector('[data-venue-overlay-close]')
                        ?.focus?.({ preventScroll: true });
                });
            }
            if(studioOnly)cell.hidden=true;
            cell.append(times, state, price);
            grid.appendChild(cell);
        }
        // All app day-dialog variants share the calendar. The original form,
        // quote, search restrictions and event actions remain authoritative.
        if (!preserve && grid.dataset.scheduleStudio === '1') {
            claimSelected=false;
            try {
                const from=dateValues[0]||data.date;
                const to=extraDate?.max||dateValues.at(-1)||data.date;
                const court=String(data.venue_court_id);
                if(studioCourt!==court){studioRange=null;studioScroll=null;studioCourt=court;}
                studioRange=studioWindow(from,to,data.date,studioRange,studioView==="day"?1:31);
                const signal=loading?.signal;
                scheduleGrid = mountDayDialogGrid(grid, data, {
                    range:studioRange,navigation:{from,to},signal,scroll:studioScroll,compact,singleDay:studioView==="day",
                    rentalToolbar:fullRentalToolbar(),
                    courtOptions:rentalSearch?.courts||(eventRentalContext?eventRentalCourts:[]),selectedCourt:court,
                    initialTime:initialRentalTime,
                    onChangeCourt:id=>{
                        if(inquiryDrawer?.isOpen())return;
                        const target=(rentalSearch?.courts||(eventRentalContext?eventRentalCourts:[])).find(item=>String(item.id)===String(id));
                        if(!target||String(target.id)===String(dayBookingDialog.dataset.courtId))return;
                        if(rentalSearch)selectRentalCourt(target,activeDate);
                        else{
                            studioScroll=null;studioRange=null;
                            dayBookingDialog.dataset.courtId=String(target.id);
                            dayBookingDialog.dataset.courtName=target.name;
                            syncCourtDates(target.id);
                            void showDay(allowedDate(activeDate)?activeDate:dateValues[0]);
                        }
                    },
                    onRefresh:()=>{
                        if(inquiryDrawer?.isOpen()||!activeDate)return;
                        void showDay(activeDate,null,{force:true});
                    },
                    loadDays:(excludeDates,onDay)=>{
                        const excluded=new Set(excludeDates);
                        for(const [date,raw] of initialDays??[]){
                            if(!excluded.has(date)&&date>=studioRange.from&&date<=studioRange.to){
                                onDay(date,filterDayData(raw));excluded.add(date);
                            }
                        }
                        return loadCalendarDays({
                            dayUrl:dayBookingDialog.dataset.dayUrl,courtId:court,dateRange:studioRange,
                            excludeDates:[...excluded],signal,pricePreviewOnly:previewOnly,scope:data.scope,timezone:data.timezone,
                            privateClaims:privateClaims(),privateCache:privateCalendarCache,priorityDate:data.date,
                            onDay:(date,raw)=>onDay(date,filterDayData(raw)),
                        });
                    },
                    onNavigate:(date,options)=>{
                        if(!eventFreeRental&&scheduleGrid?.hasDay(date)){if(activateStudioDay(date))scheduleGrid.revealDate(date);return;}
                        if(options?.window&&!scheduleGrid?.containsDate(date)){studioRange=null;studioScroll=null;}
                        void showDay(date);
                    },
                    onOtherDate:(slot,intent)=>{
                        const startsAt=String(Math.floor(slot.start/60)).padStart(2,'0')+':'+String(slot.start%60).padStart(2,'0');
                        if(intent==='select'&&!eventFreeRental){
                            if(!activateStudioDay(slot.date))return;
                            const index=response.slots.findIndex(item=>item.starts_at===startsAt);
                            if(index>=0)toggleSlot(index);
                            return;
                        }
                        void showDay(slot.date,{startsAt,intent:intent==='select'&&slot.inquiryAllowed&&!slot.selectable?'inquiry':intent,bookingKey:slot.groupKey?.slice(slot.date.length+1)||null});
                    },
                    allowExternalClaim:claimEnabled(),
                    allowOwnedRental:eventRentalContext&&claimEnabled(),
                    onClaimChange:payload=>{
                        claimSelected=!!payload;
                        ++previewSequence;selection=[];previewMinor=null;bookingButton.disabled=true;
                        bookingButton.textContent=defaultBookingLabel;
                        if(payload){summary.textContent='Выбрана внешняя аренда';minimum.textContent='Повторная оплата не требуется';}
                        else redrawSelection();
                    },
                    onOpenClaim:openClaim,
                    onClaimError:message=>{status.hidden=false;status.textContent=message;},
                    onClearSelection:()=>{selection=[];redrawSelection();},
                    readOnly:!!rentalSearch?.readOnly,
                    allowInquiry:directInquiryEnabled(),
                    showOccupiedDetails:!previewOnly&&!rentalSearch?.readOnly,
                    onOpenClaimConversation:url=>{const target=sameOriginUrl(url,location.href);if(target)location.assign(target.href);},
                    showKnownUnknownPrices:previewOnly,
                    onSelect: index => toggleSlot(index),
                    onOccupied: (startsAt,date) => {
                        if(date!==activeDate&&!activateStudioDay(date))return;
                        Array.from(grid.children).find(cell =>
                            cell.dataset.bookingStartsAt === startsAt && cell.dataset.slotStatus === 'booked')?.click();
                    },
                    onError: () => {scheduleGrid=null;studioLoadError(data.date);},
                });
                if(!scheduleGrid){studioLoadError(data.date);return;}
                initialRentalTime="";
            } catch { clearScheduleGrid();studioLoadError(data.date);return; }
        }
        // Keep the update timestamp available on hover/focus, without
        // taking space from the future day-info / promotion area.
        heading.title = data.last_updated_at
            ? 'up: ' + data.last_updated_at.slice(0, 16) + ' (UTC +3)'
            : '';
        // An unavailable freshness check must never look like a clickable
        // free slot. Keep the reason visible instead of a silent disabled CTA.
        const warning = data.freshness_mode==='interval' && data.stale
            ? 'Часть расписания устарела. Доступны только подтверждённые интервалы.' : data.stale
            ? (data.refresh_message || 'Расписание устарело. Выбор времени временно недоступен.')
            : (data.refresh_state === 'failed' ? data.refresh_message : null);
        status.textContent = warning || '';
        status.hidden = !warning;
        if (rentalSearch && !data.slots.some(slot => rentalSearch.readOnly ? ['available','requestable'].includes(slot.status) : canChooseSlot(slot))) {
            status.hidden = false;
            status.textContent = warning || (data.slots.some(slot => slot.status === 'unknown')
                ? 'На этот день пока нет подтверждённого расписания. Выбери другой день или зал.'
                : previewOnly ? 'Нет интервалов с доступным расчётом. Можно посмотреть расписание и известные цены.' : 'На этот день подходящих интервалов нет. Выбери другой день или зал либо вернись к условиям.');
        }
        if (!rentalSearch) updateDayOccupancy(data.date, data.slots, !!data.occupancy_requires_confirmation, data.occupancy_summary);
        const selectedDateButton = dateButtons.find(button => button.dataset.venueDayDate === data.date);
        const hours = selectedDateButton?.querySelector('.app-venue-day-dialog__date-hours');
        if (!rentalSearch && hours && data.slots.length) {
            const last = data.slots.at(-1).ends_at;
            hours.textContent = displayClock(data.slots[0].starts_at) + '–' + displayClock(last);
        }
        redrawSelection();
    }

    function activateStudioDay(date){
        if(claimDialog?.isOpen()||inquiryDrawer?.isOpen())return false;
        const raw=scheduleGrid?.activateDate(date);if(!raw)return false;
        detailLoading?.abort();detailLoading=null;
        ++previewSequence;response=raw;selection=[];setActiveDate(date);
        status.textContent=raw.stale?(raw.refresh_message||'Часть расписания устарела. Проверьте доступность интервала.'):(raw.refresh_state==='failed'?raw.refresh_message||'Не удалось обновить расписание.':'');status.hidden=!status.textContent;redrawSelection();
        return true;
    }
    grid.addEventListener('click', event => {
        const button = event.target.closest('button[data-slot-index]');
        if (!button || button.disabled || !response) return;
        toggleSlot(Number(button.dataset.slotIndex));
    });
    function toggleSlot(index) {
        if (claimSelected || inquiryDrawer?.isOpen() || !response || !Number.isInteger(index) || !canChooseSlot(response.slots[index])
            || rentalSearch?.readOnly) return;
        detailLoading?.abort();detailLoading=null;
        if (selection.includes(index)) {
            if (selection.length === 1) selection = [];
            else if (index === selection[0]) selection.shift();
            else if (index === selection.at(-1)) selection.pop();
            else selection = [index];
        } else if (selection.length && index === selection[0] - 1) {
            selection.unshift(index);
        } else if (selection.length && index === selection.at(-1) + 1) {
            selection.push(index);
        } else {
            selection = [index];
        }
        if (selection.length * response.step_minutes > response.maximum_minutes) {
            selection = [index];
        }
        redrawSelection();
    }

    eventInfoDialog?.querySelectorAll('[data-venue-overlay-close]').forEach(button =>
        button.addEventListener('click', () => eventInfoDialog.close()));
    eventInfoDialog?.addEventListener('click', event => {
        if (event.target === eventInfoDialog) eventInfoDialog.close();
    });
    // Open the existing event discussion/RSVP flow, not a second chat.
    // If the event has no locally rendered pane, keep the real page link.
    function openEventContext(event,eventUrl,intent){
        if(event.button!==0||event.ctrlKey||event.metaKey||event.shiftKey||event.altKey)return;
        const popup=document.querySelector('[data-venue-play-dialog]');
        const url=sameOriginUrl(eventUrl,window.location.href);
        if(!url)return;
        const request=new CustomEvent('mskba:venue-play-context',{cancelable:true,detail:{eventUrl:url.href,intent}});
        if(popup&&!popup.dispatchEvent(request)){
            event.preventDefault();
            if(eventInfoDialog?.open)eventInfoDialog.close();
        }else{
            // The later event may not be rendered in the venue popup. The real
            // page receives the visitor's exact intent, not an automatic GET action.
            try{stageEventPreviewIntent(window.sessionStorage,url.href,intent,window.location.href);}catch{}
        }
    }

    const close = () => {
        if(claimDialog?.isOpen())return;
        if (inquiryDrawer?.isOpen()) {inquiryDrawer.close();return;}
        if (eventInfoDialog?.open) eventInfoDialog.close();
        previewMinor = null;
        ++previewSequence;
        detailLoading?.abort();detailLoading=null;
        loading?.abort();
        loading = null;
        if (inline) {
            resetSearch();
            setStudioView('full');
            void showDay(activeDate || dateValues[0]);
        } else if (dayBookingDialog.open) dayBookingDialog.close();
    };
    dayBookingDialog.querySelectorAll('[data-venue-overlay-close]').forEach(button =>
        button.addEventListener('click', close));
    let dayOutside = false;
    dayBookingDialog.addEventListener('pointerdown', event => { dayOutside = event.target === dayBookingDialog; });
    dayBookingDialog.addEventListener('pointerup', event => {
        if (!inline && dayOutside && event.target === dayBookingDialog) close();
        dayOutside = false;
    });
    dayBookingDialog.addEventListener('pointercancel', () => {dayOutside = false;});
    dayBookingDialog.addEventListener('close', () => {
        claimSelected=false;claimDialog?.close();
        priming?.controller.abort();priming=null;
        clearScheduleGrid();studioRange=null;studioCourt=null;studioScroll=null;studioView="full";
        detailLoading?.abort();detailLoading=null;
        loading?.abort();
        loading = null;
        response = null;
        selection = [];
        ++previewSequence;
        bookingButton.disabled = true;
        resetSearch();
    });
    searchBack?.addEventListener('click', () => {
        const back = rentalSearch?.back;
        close();
        back?.();
    });

    function setActiveDate(date) {
        activeDate = date;
        if (extraDate && !extraDateLabel?.hidden) extraDate.value = date;
        if (rentalSearch && searchNote) {
            searchNote.textContent = isPreferredDate(date) ? rentalSearch.note
                : 'Ты смотришь другой день. Даты исходного запроса выделены рамкой.';
        }
        const dates = visibleDates();
        const index = dates.indexOf(date);
        dateButtons.forEach(button => {
            const selected = button.dataset.venueDayDate === date;
            button.setAttribute('aria-pressed', String(selected));
        });
        dateNav.forEach(button => {
            const offset = Number(button.dataset.venueDayNav);
            button.disabled = index < 0 || index + offset < 0 || index + offset >= dates.length;
        });
    }

    // Scroll only the horizontal date strip, never the dialog/body. The frame
    // extends 4px beyond a date item, so fit the full preferred group initially.
    function alignDates(date, preferredGroup = false) {
        if (!calendar?.getBoundingClientRect) return;
        const active = dateButtons.find(button => button.dataset.venueDayDate === date)?.parentElement;
        const preferred = preferredGroup ? dateButtons.filter(button => isPreferredDate(button.dataset.venueDayDate)).map(button => button.parentElement) : [];
        const first = preferred[0] || active, last = preferred.at(-1) || active;
        if (!first?.getBoundingClientRect || !last?.getBoundingClientRect) return;
        const strip = calendar.getBoundingClientRect(), left = first.getBoundingClientRect().left - 4,
            right = last.getBoundingClientRect().right + 4, padding = 6;
        const room = calendar.clientWidth - padding * 2;
        if (right - left > room || left < strip.left + padding) calendar.scrollLeft += left - strip.left - padding;
        else if (right > strip.left + calendar.clientWidth - padding) calendar.scrollLeft += right - strip.left - calendar.clientWidth + padding;
    }

    function studioLoadError(date,message='Не удалось загрузить расписание.'){
        grid.replaceChildren();grid.removeAttribute('aria-busy');
        dayBookingDialog.classList.toggle('is-studio-loading',false);
        bookingButton.disabled=true;status.hidden=false;status.textContent=message;
        const retry=document.createElement('button');retry.type='button';retry.className='button secondary';
        retry.textContent='Повторить';retry.addEventListener('click',()=>void showDay(date,null,{force:true}));grid.appendChild(retry);
    }
    function resumeDaySelection(resumeBooking){
            if (resumeBooking?.intent) {
                // An overview selection is only a navigation intent. Re-read
                // the fresh slot before selecting or opening its booking.
                const index = response.slots.findIndex(slot => slot.starts_at === resumeBooking.startsAt);
                const fresh = response.slots[index];
                if (resumeBooking.intent === 'select' && fresh?.selectable && !slotUnverified(response,fresh)) toggleSlot(index);
                else if (resumeBooking.intent === 'inquiry' && fresh?.inquiry_allowed === true && directInquiryEnabled()) toggleSlot(index);
                else if (resumeBooking.intent === 'occupied' && fresh?.status === 'booked' && (!resumeBooking.bookingKey || fresh.booking_group?.key === resumeBooking.bookingKey)) {
                    const group = groupDayBookingSlots(response.slots).find(item =>
                        index >= item.firstIndex && index <= item.lastIndex);
                    Array.from(grid.children).find(cell =>
                        cell.dataset.bookingStartsAt === group?.first.starts_at && cell.dataset.slotStatus === 'booked')?.click();
                } else {
                    status.hidden = false;
                    status.textContent = 'Данные интервала изменились. Проверьте актуальное расписание.';
                }
            } else if (resumeBooking) {
                const match = Array.from(grid.children).find(cell =>
                    cell.dataset.bookingStartsAt === resumeBooking.startsAt
                    && (!resumeBooking.bookingKey
                        || cell.dataset.bookingKey === resumeBooking.bookingKey));
                match?.click?.();
            }
    }
    function dayRequestUrl(date){
        const url=new URL(dayBookingDialog.dataset.dayUrl,window.location.href);
        if(privateClaims())url.searchParams.set('claim_details','1');
        url.searchParams.set('date',date);
        if (previewOnly) url.searchParams.set('price_preview_only','1');
        url.searchParams.set('venue_court_id',dayBookingDialog.dataset.courtId);
        return url;
    }
    async function refreshStudioDetail(date,resumeBooking){
        detailLoading?.abort();
        const controller=new AbortController();detailLoading=controller;
        const mounted=scheduleGrid;
        ++previewSequence;selection=[];redrawSelection();bookingButton.disabled=true;
        status.hidden=false;status.textContent='Проверяем выбранный интервал…';
        try{
            const result=await fetch(dayRequestUrl(date),{credentials:'same-origin',headers:{Accept:'application/json'},cache:'no-store',signal:controller.signal});
            const data=await result.json();
            if(controller.signal.aborted||mounted!==scheduleGrid||!dayBookingDialog.open)return;
            if(!result.ok)throw new Error(data.message||'Не удалось проверить интервал');
            if(data.date!==date||String(data.venue_court_id)!==String(dayBookingDialog.dataset.courtId))throw new Error('Расписание изменилось');
            renderSlots(data,{preserve:true});setActiveDate(date);resumeDaySelection(resumeBooking);
            if(!resumeBooking)scheduleGrid.revealDate(date);
        }catch(error){
            if(controller.signal.aborted||mounted!==scheduleGrid)return;
            status.hidden=false;status.textContent=error.message||'Не удалось проверить интервал';
        }finally{if(detailLoading===controller)detailLoading=null;}
    }
    async function showDay(date, resumeBooking = null, {force=false} = {}) {
        if (claimDialog?.isOpen() || inquiryDrawer?.isOpen() || !date || !allowedDate(date)) return;
        scheduleGrid?.clearClaim();claimSelected=false;
        // The venue overview may have many halls with different free slots.
        // Never silently book the first hall when no explicit selection exists.
        if (!dayBookingDialog.dataset.courtId) {
            window.dispatchEvent(new CustomEvent('mskba:venue-court-selection-required', {
                detail: {date},
            }));
            return;
        }
        if(!force&&studioOnly&&scheduleGrid&&studioCourt===String(dayBookingDialog.dataset.courtId)&&scheduleGrid.containsDate(date)){
            return refreshStudioDetail(date,resumeBooking);
        }
        detailLoading?.abort();detailLoading=null;
        ++previewSequence;
        loading?.abort();
        loading = new AbortController();
        const signal = loading.signal;
        if(force){invalidateCalendarCache();clearPrivateCalendar();}
        response = null;
        selection = [];
        summary.textContent=previewOnly?'Выберите время':'Выберите свободные интервалы';minimum.textContent='';
        bookingButton.disabled = true;
        bookingButton.textContent = defaultBookingLabel;
        previewMinor = null;
        bookingButton.removeAttribute('formaction');
        if(scheduleGrid&&studioRange)studioScroll=scheduleGrid.scrollPosition();
        clearScheduleGrid();
        grid.replaceChildren();
        grid.setAttribute('aria-busy', 'true');
        // Reuse the branded UI Kit skeleton, never ad-hoc grey rectangles.
        // The loading shapes are decorative; the live status announces progress.
        if(studioOnly){
            dayBookingDialog.classList.toggle('is-studio-loading',true);
            const layer=document.createElement('div');layer.className='schedule-studio-loading-layer';
            layer.textContent='Загружаем расписание…';layer.setAttribute('role','status');grid.appendChild(layer);
        }else for (let i = 0; i < 4; i++) {
            const placeholder = document.createElement('div');
            placeholder.className = 'skeleton app-venue-day-dialog__slot-skeleton';
            placeholder.setAttribute('aria-hidden', 'true');
            for (let line = 0; line < 3; line++) {
                placeholder.appendChild(document.createElement('span'));
            }
            grid.appendChild(placeholder);
        }
        heading.removeAttribute('title');
        const shouldAlign = alignPreference || !dayBookingDialog.open || activeDate !== date;
        const preferredGroup = alignPreference;
        alignPreference = false;
        setActiveDate(date);
        const label = dateButtons.find(button => button.dataset.venueDayDate === date)
            ?.querySelector('strong')?.textContent || date;
        heading.textContent = dayBookingDialog.dataset.venueName
            ? [dayBookingDialog.dataset.venueName, dayBookingDialog.dataset.courtName].filter(Boolean).join(' · ')
            : (previewOnly ? 'Расписание и цены · ' : rentalSearch?.readOnly ? 'Занятость · ' : rentalSearch ? 'Аренда · ' : 'Расписание · ')
            + (dayBookingDialog.dataset.courtName ? dayBookingDialog.dataset.courtName + ' · ' : '')
            + label;
        status.hidden = false;
        status.textContent = 'Проверяем расписание…';
        if (!dayBookingDialog.open) {
            if(inline)dayBookingDialog.setAttribute('open','');
            else dayBookingDialog.showModal();
        }
        if (shouldAlign) alignDates(date, preferredGroup);
        try {
            const context=calendarContext(date);
            const browsing=studioOnly&&!force&&!resumeBooking&&!eventFreeRental;
            const cached=browsing?readCachedCalendarDay(context,privateClaims()?{cache:privateCalendarCache}:{}):null;
            if(cached){
                renderSlots(cached,{compact:true});
                dayBookingDialog.classList.toggle('is-studio-loading',false);
                return;
            }
            if(browsing&&studioView==='full'){
                const batch=await primeCalendar(date);
                if(signal.aborted||!dayBookingDialog.open)return;
                const first=batch?.days.get(date);
                if(first){
                    renderSlots(first,{compact:true,initialDays:batch.days});
                    dayBookingDialog.classList.toggle('is-studio-loading',false);
                    return;
                }
            }
            const started=Date.now();
            const url=dayRequestUrl(date);
            const result = await fetch(url, {
                credentials: 'same-origin',
                headers: {'Accept': 'application/json'},
                cache: 'no-store',
                signal,
            });
            const data = await result.json();
            if (!result.ok) throw new Error(data.message || 'Не удалось загрузить расписание');
            if (signal.aborted || !dayBookingDialog.open) return;
            if(studioOnly&&(data.date!==date||String(data.venue_court_id)!==String(dayBookingDialog.dataset.courtId)))throw new Error('Расписание изменилось');
            if(studioOnly){
                try{rememberPublicCalendarDay({...context,timezone:data.timezone},data,{started,...(privateClaims()?{cache:privateCalendarCache,privateClaims:true}:{})});}catch{}
            }
            renderSlots(data);
            dayBookingDialog.classList.toggle('is-studio-loading',false);
            if(studioOnly&&!scheduleGrid)return;
            resumeDaySelection(resumeBooking);
        } catch (error) {
            if (signal.aborted || !dayBookingDialog.open) return;
            if(studioOnly){studioLoadError(date,error.message||'Не удалось получить расписание.');return;}
            status.textContent = error.message || 'Не удалось получить расписание.';
            status.hidden = false;
            grid.replaceChildren();
            dayBookingDialog.classList.toggle('has-studio-calendar',false);
            grid.removeAttribute('aria-busy');
            bookingButton.disabled = true;
        }
    }

    const boundDayOpenButtons = new WeakSet();
    function bindDayOpenButtons() {
        document.querySelectorAll('[data-venue-day-open]').forEach(button => {
            if (boundDayOpenButtons.has(button)) return;
            boundDayOpenButtons.add(button);
            button.addEventListener('click', () => {
                if (button.disabled) return;
                const courtId = Number(button.dataset.courtId);
                if (Number.isSafeInteger(courtId) && courtId > 0) {
                    dayBookingDialog.dispatchEvent(new CustomEvent('mskba:choose-court', {
                        detail: {courtId, date: button.dataset.dayDate, viewMode:"day"},
                    }));
                } else {
                    // Preserve the Promise for callers (including booking tests).
                    setStudioView("day");
                    return showDay(button.dataset.dayDate);
                }
            });
        });
    }
    if (!previewOnly) bindDayOpenButtons();
    if (!previewOnly) document.addEventListener('mskba:venue-schedule-replaced', () => {
        bindDayOpenButtons();
        if (!dayBookingDialog.open && dayBookingDialog.dataset.courtId) {
            syncCourtDates(dayBookingDialog.dataset.courtId);
        }
    });
    dateButtons.forEach(button => {
        button.addEventListener('click', () => void showDay(button.dataset.venueDayDate));
    });
    extraDate?.addEventListener('change', () => {
        if (allowedDate(extraDate.value)) void showDay(extraDate.value);
    });
    dateNav.forEach(button => {
        button.addEventListener('click', () => {
            const dates = visibleDates();
            const nextIndex = dates.indexOf(activeDate) + Number(button.dataset.venueDayNav);
            if (nextIndex >= 0 && nextIndex < dates.length) void showDay(dates[nextIndex]);
        });
    });
    // The review page opens the same dialog after a court change. The
    // original priced quote is not replaced until the visitor confirms slots.
    // Restore the same booking popup after normal login, social login or
    // registration redirect; the fresh day request resolves new owner rights.
    // Populate the date strip for the selected court, rather than using
    // common venue hours or the primary court's percentage for every hall.
    function syncCourtDates(courtId) {
        const group = document.querySelector('[data-venue-schedule-court="' + courtId + '"]');
        if (extraDate && extraDateLabel) {
            const max = group?.dataset.calendarMaxDate || calendarMaxDates[String(courtId)];
            extraDateLabel.hidden = !max || !/^\d{4}-\d{2}-\d{2}$/.test(max) || max <= dateValues.at(-1);
            extraDate.min = dateValues[0] || '';
            extraDate.max = extraDateLabel.hidden ? '' : max;
            extraDate.value = activeDate && allowedDate(activeDate) ? activeDate : dateValues[0] || '';
        }
        if (previewOnly) return;
        if (group) dayBookingDialog.dataset.courtName = group.dataset.courtName || '';
        if (!group && [dayBookingDialog.dataset.eventCalendarCourt, dayBookingDialog.dataset.initialCalendarCourt].includes(String(courtId))) return;
        dateButtons.forEach(button => {
            const source = group?.querySelector('[data-venue-day-entry][data-day-date="'
                + button.dataset.venueDayDate + '"]');
            const hours = button.querySelector('.app-venue-day-dialog__date-hours');
            const item = button.closest?.('[data-day-date]');
            const target = item?.querySelector('[data-day-occupancy]');
            const sourceProgress = source?.querySelector('[data-day-occupancy]');
            const sourceBooked = sourceProgress?.querySelector('[data-day-occupancy-booked]');
            if (hours) hours.textContent = source
                ? (source.querySelector('.app-venue-schedule__hours span')?.textContent?.trim()
                    || 'Не работает') : 'Время уточняется';
            if (target) {
                const unknown = !sourceProgress || sourceProgress.classList.contains('is-unknown');
                const requestOnly = !!sourceProgress?.classList.contains('is-request-only');
                target.classList.toggle('is-request-only', requestOnly);
                const label = unknown ? (requestOnly ? 'Занятость уточняется' : 'Нет данных о занятости')
                    : (sourceProgress.getAttribute('aria-label') || 'Нет данных о занятости');
                target.classList.toggle('is-unknown', unknown);
                target.setAttribute('aria-label', label);
                target.title = label;
                const bar = target.querySelector('[data-day-occupancy-booked]');
                if (bar) bar.style.width = unknown ? '0%' : (sourceBooked?.style.width || '0%');
            }
        });
    }
    if (dayBookingDialog.dataset.courtId) syncCourtDates(dayBookingDialog.dataset.courtId);
    if(eventRentalContext&&!eventFreeRental){
        const warm=()=>{
            const date=dayBookingDialog.dataset.originalDate;
            if(!dayBookingDialog.open&&allowedDate(date)&&dayBookingDialog.dataset.courtId){
                const context=calendarContext(date);
                if(!readCachedCalendarDay(context,privateClaims()?{cache:privateCalendarCache}:{}))void primeCalendar(date);
            }
        };
        document.addEventListener('pointerover',event=>{if(event.target.closest('[data-event-rental-open]'))warm();});
        document.addEventListener('focusin',event=>{if(event.target.closest('[data-event-rental-open]'))warm();});
        const button=document.querySelector('[data-event-rental-open]');
        if(button&&typeof IntersectionObserver!=='undefined'){
            const observer=new IntersectionObserver(entries=>{
                if(entries.some(entry=>entry.isIntersecting)){observer.disconnect();warm();}
            },{rootMargin:'100px'});
            observer.observe(button);
        }
    }

    const pendingClaim = claimEnabled()?readClaimResume():null;
    if(pendingClaim&&/^\d+$/.test(String(pendingClaim.venue_court_id))){
        try{sessionStorage.removeItem(claimResumeKey);}catch{}
        setStudioView(pendingClaim.studioView);
        dayBookingDialog.dataset.courtId=String(pendingClaim.venue_court_id);syncCourtDates(pendingClaim.venue_court_id);
        if(allowedDate(pendingClaim.date))void showDay(pendingClaim.date,null,{force:true}).then(()=>{
            if(response?.viewer_authenticated===true&&scheduleGrid?.restoreClaim(pendingClaim)){
                const {studioView: savedView,...claim}=pendingClaim;openClaim(claim);
            }
            else {status.hidden=false;status.textContent='Данные интервала изменились. Выберите время заново.';}
        });
    }
    const pendingResume = previewOnly||pendingClaim ? null : readBookingResume();
    if (pendingResume?.courtId && /^\d+$/.test(String(pendingResume.courtId))) {
        dayBookingDialog.dataset.courtId = pendingResume.courtId;
        syncCourtDates(pendingResume.courtId);
    }
    if (pendingResume && allowedDate(pendingResume.date)) {
        setStudioView(pendingResume.studioView);
        try { window.sessionStorage?.removeItem(bookingResumeKey); } catch { /* optional */ }
        if (pendingResume.courtId) {
            dayBookingDialog.dataset.courtId = pendingResume.courtId;
            syncCourtDates(pendingResume.courtId);
        }
        void showDay(pendingResume.date, pendingResume);
    }

    if(inline && !pendingClaim && !pendingResume && dateValues.length){
        void showDay(dateValues[0]);
    }

    function selectRentalCourt(court,date){
        if(!court||!rentalSearch)return;
        if(String(court.id)!==String(dayBookingDialog.dataset.courtId)){
            studioScroll=null;studioRange=null;
        }
        dayBookingDialog.dataset.courtId=String(court.id);
        syncCourtDates(court.id);
        dayBookingDialog.dataset.courtName=court.name;
        searchCourts.querySelectorAll('button').forEach(button=>
            button.setAttribute('aria-pressed',String(button.dataset.courtId===String(court.id))));
        void showDay(allowedDate(date)?date:(allowedDate(rentalSearch.criteria.from)?rentalSearch.criteria.from:dateValues[0]));
    }

    dayBookingDialog.addEventListener('mskba:rental-search', event => {
        setStudioView('full');
        rentalSearch = event.detail;
        initialRentalTime=rentalSearch?.initialTime||"";
        if (!rentalSearch || !searchHeader || !searchCourts) return;
        dayBookingDialog.classList.toggle('is-rental-search', true);
        searchHeader.hidden = false;
        const progress=searchHeader.querySelector?.('.mskba-wizard__progress');
        if(progress)progress.hidden=!!rentalSearch.direct;
        dayBookingDialog.classList.toggle('is-availability-view', !!rentalSearch.readOnly);
        bookingButton.hidden = !!rentalSearch.readOnly;
        searchNote.textContent = rentalSearch.note;
        searchBack.hidden = false;
        searchBack.textContent=rentalSearch.direct?'Изменить дату':'Назад';
        markPreferredDates();
        alignPreference = true;
        searchCourts.replaceChildren();
        searchCourts.hidden = studioOnly || rentalSearch.courts.length <= 1;
        for (const court of (studioOnly?[]:rentalSearch.courts)) {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'button secondary';
            button.dataset.courtId = String(court.id);
            button.textContent = court.name;
            button.addEventListener('click', () => selectRentalCourt(court, activeDate || rentalSearch.criteria.from));
            searchCourts.appendChild(button);
        }
        selectRentalCourt(rentalSearch.courts.find(court => String(court.id) === String(rentalSearch.courtId)), rentalSearch.date);
    });
    dayBookingDialog.addEventListener('mskba:choose-court', event => {
        resetSearch();
        setStudioView(event.detail?.viewMode);
        if(eventRentalContext)initialRentalTime=event.detail?.initialTime||"";
        const nextCourt = Number(event.detail?.courtId);
        if (Number.isSafeInteger(nextCourt) && nextCourt > 0) {
            if (String(nextCourt) !== dayBookingDialog.dataset.courtId) {
                // Invalidate every day cell before requesting this court's slots.
                loading?.abort();
                response = null;
                selection = [];
                bookingButton.disabled = true;
                clearScheduleGrid();
                grid.replaceChildren();
                dayBookingDialog.dataset.courtId = String(nextCourt);
            }
        }
        if (dayBookingDialog.dataset.courtId) syncCourtDates(dayBookingDialog.dataset.courtId);
        const preferredDate = event.detail?.date;
        const overviewIntent = ['select','occupied','inquiry'].includes(event.detail?.intent)
            && allowedDate(preferredDate) && typeof event.detail.startsAt === 'string'
            ? {intent:event.detail.intent,startsAt:event.detail.startsAt,bookingKey:event.detail.bookingKey||null} : null;
        void showDay(allowedDate(preferredDate) ? preferredDate
            : (allowedDate(activeDate) ? activeDate : dateValues[0]), overviewIntent);
    });
}


// Public read-only models: load Three.js only near the visible scene.
const publicCourtScenes=new Map();
const gameHash='#game';
function gameSceneRoot(){
    for(const [root,state] of publicCourtScenes)if(state.dialog?.open&&state.hashManaged)return root;
    return document.querySelector('[data-public-court-scene]:not([data-public-scene-static])')
        || null;
}
function setGameHash(open){
    if(open && location.hash!==gameHash)history.replaceState(history.state,'',location.pathname+location.search+gameHash);
    else if(!open && location.hash===gameHash)history.replaceState(history.state,'',location.pathname+location.search);
}
function syncGameHash(){
    if(location.hash===gameHash){
        const root=gameSceneRoot();
        if(root)publicCourtScenes.get(root)?.load();
    }else{
        for(const state of publicCourtScenes.values())if(state.dialog?.open && state.hashManaged)state.dialog.close();
    }
}
function initPublicCourtScenes(){
 for(const [root,state] of publicCourtScenes){
    if(!root.isConnected || (state.scope && !state.scope.isConnected)){
        state.observer.disconnect();
        if(state.dialog?.open){state.removing=true;state.dialog.close();}
        state.scene?.dispose();
        publicCourtScenes.delete(root);
    }
 }
 document.querySelectorAll('[data-public-court-scene]').forEach(root=>{
    if(publicCourtScenes.has(root))return;
    const state={scope:root.closest('[data-venue-schedule-court]')};
    const load=()=>{
        if(state.open){if(location.hash===gameHash && root===gameSceneRoot())state.open();return;}
        if(state.loading)return;
        state.loading=true;
        observer.disconnect();
        const config=JSON.parse(root.querySelector('[data-court-scene-config]').textContent);
        import('./venue-creator-scene.js').then(({mountCourtScene})=>{
            if(!root.isConnected || !publicCourtScenes.has(root))return;
            const scene=mountCourtScene(root,()=>config,()=>!root.hasAttribute('data-public-scene-static'),{compact:true,play:root.hasAttribute('data-court-game-id'),courtId:root.dataset.courtGameId||null,players:JSON.parse(root.querySelector('[data-court-game-players]')?.textContent||'[]')});
            state.scene=scene;
            if(!scene){root.hidden=true;return;}
            scene.setView(1);
            const expand=root.querySelector('[data-public-scene-expand]');
            if(!expand)return;
            expand.hidden=false;
            const dialog=document.createElement('dialog');
            state.dialog=dialog;
            dialog.className='app-venue-court-scene-dialog';
            dialog.setAttribute('aria-label','3D-модель игровой зоны');
            const anchor=document.createComment('public court scene');
            const icon=expand.innerHTML;
            const playable=root.hasAttribute('data-court-game-id');
            let immersion=null,fullscreenPending=false;
            const fullscreenElement=()=>document.fullscreenElement||document.webkitFullscreenElement||null;
            const requestNative=root.requestFullscreen||root.webkitRequestFullscreen;
            const exitNative=()=>document.exitFullscreen||document.webkitExitFullscreen;
            const nativeAvailable=()=>typeof requestNative==='function'&&
                (document.fullscreenEnabled??document.webkitFullscreenEnabled??true);
            const standalone=()=>window.matchMedia('(display-mode: standalone)').matches||
                window.matchMedia('(display-mode: fullscreen)').matches||navigator.standalone===true;
            const immersiveButton=document.createElement('button');
            immersiveButton.type='button';
            immersiveButton.className='app-venue-court-immersive';
            immersiveButton.hidden=true;
            const immersiveHelp=document.createElement('div');
            immersiveHelp.className='app-venue-court-immersive-help';
            immersiveHelp.hidden=true;
            immersiveHelp.setAttribute('role','status');
            immersiveHelp.textContent='Браузер не разрешает скрыть свои панели из игры. В Safari открой меню страницы и выбери «Скрыть панель инструментов». Для возврата коснись края экрана с панелью. Для игры без адресной строки можно добавить сайт на экран «Домой» с опцией «Открыть как веб-приложение».';
            if(playable)root.append(immersiveButton,immersiveHelp);
            function updateImmersion(){
                const active=fullscreenElement()===root;
                const label=active?'Вернуть панели браузера':nativeAvailable()?'Во весь экран':'Как скрыть панели браузера';
                immersiveButton.hidden=!playable||!dialog.open||(!active&&standalone());
                immersiveButton.textContent=active?'↙':'⛶';
                immersiveButton.title=label;
                immersiveButton.setAttribute('aria-label',label);
                immersiveButton.setAttribute('aria-pressed',String(active));
                if(active)immersiveHelp.hidden=true;
                scene.request();
            }
            function leaveNative(){
                if(fullscreenElement()!==root)return;
                try{Promise.resolve(exitNative()?.call(document)).catch(()=>{});}catch{/* Browser already exited. */}
            }
            function enterNative(showHelp=false){
                if(!playable||!dialog.open||fullscreenPending||standalone()||fullscreenElement())return;
                if(!nativeAvailable()){
                    if(showHelp)immersiveHelp.hidden=false;
                    return;
                }
                fullscreenPending=true;
                try{
                    // Call inside the trusted click, before any asynchronous work.
                    Promise.resolve(requestNative===root.requestFullscreen?requestNative.call(root,{navigationUI:'hide'}):requestNative.call(root)).then(()=>{
                        if(!dialog.open)leaveNative();
                        else updateImmersion();
                    }).catch(()=>{if(showHelp&&dialog.open)immersiveHelp.hidden=false;})
                        .finally(()=>{fullscreenPending=false;});
                }catch{
                    fullscreenPending=false;
                    if(showHelp)immersiveHelp.hidden=false;
                }
            }
            immersiveButton.addEventListener('click',()=>{
                if(fullscreenElement()===root){leaveNative();return;}
                if(!immersiveHelp.hidden){immersiveHelp.hidden=true;return;}
                enterNative(true);
            });
            const editable=node=>(node instanceof Element?node:node?.parentElement)
                ?.closest('input:not([type=range]):not([type=checkbox]):not([type=radio]), textarea, select, [contenteditable]:not([contenteditable="false"])');
            function startImmersion(){
                if(!playable)return;
                immersion?.abort();
                immersion=new AbortController();
                const signal=immersion.signal;
                // Do not cancel touchstart/pointerdown: dragging, multitouch,
                // sliders, controls and scrolling panels must still work.
                const blockSelection=event=>{
                    if(!editable(event.target)&&event.cancelable)event.preventDefault();
                };
                for(const name of ['contextmenu','selectstart'])
                    dialog.addEventListener(name,blockSelection,{capture:true,signal});
                document.addEventListener('selectionchange',()=>{
                    if(!dialog.open||editable(document.activeElement))return;
                    const selection=window.getSelection();
                    if(selection&&!selection.isCollapsed&&selection.rangeCount&&selection.getRangeAt(0).intersectsNode(dialog)&&!editable(selection.anchorNode)&&!editable(selection.focusNode))
                        selection.removeAllRanges();
                },{signal});
                document.addEventListener('fullscreenchange',updateImmersion,{signal});
                document.addEventListener('webkitfullscreenchange',updateImmersion,{signal});
                updateImmersion();
            }
            function restore(){
                if(!anchor.parentNode)return;
                immersion?.abort();immersion=null;
                immersiveButton.hidden=immersiveHelp.hidden=true;
                leaveNative();
                anchor.replaceWith(root);
                root.classList.remove('is-expanded');
                expand.innerHTML=icon;
                expand.setAttribute('aria-label','На весь экран');
                expand.setAttribute('aria-expanded','false');
                dialog.remove();
                scene.request();
                if(state.hashManaged&&!state.removing)setGameHash(false);
                state.hashManaged=false;
                if(!state.removing)expand.focus({preventScroll:true});
            }
            dialog.addEventListener('close',restore);
            function open(fromClick=false){
                if(dialog.open)return;
                if(!root.isConnected)return;
                if([...publicCourtScenes.values()].some(other=>other!==state&&other.dialog?.open))return;
                const managesHash=root===gameSceneRoot();
                root.before(anchor);
                document.body.append(dialog);
                dialog.append(root);
                root.classList.add('is-expanded');
                expand.textContent='×';
                expand.setAttribute('aria-label','Закрыть полноэкранный просмотр');
                expand.setAttribute('aria-expanded','true');
                try{
                    dialog.showModal();
                    state.hashManaged=managesHash;
                    if(state.hashManaged)setGameHash(true);
                    startImmersion();
                    if(fromClick&&window.matchMedia('(pointer: coarse)').matches)enterNative();
                    scene.request();
                }catch{restore();}
            }
            state.open=open;
            expand.addEventListener('click',()=>{if(dialog.open)dialog.close();else open(true);});
            if(location.hash===gameHash && root===gameSceneRoot())open();
        }).catch(()=>{root.hidden=true;}).finally(()=>{state.loading=false;});
    };
    state.load=load;
    const observer=new IntersectionObserver(entries=>{
        if(entries.some(entry=>entry.isIntersecting))load();
    },{rootMargin:'160px'});
    state.observer=observer;
    publicCourtScenes.set(root,state);
    observer.observe(root);
 });
 syncGameHash();
}
initPublicCourtScenes();
document.addEventListener('mskba:venue-schedule-replaced',initPublicCourtScenes);
window.addEventListener('hashchange',syncGameHash);

// Acknowledge the cashback offer per venue, including anonymous visitors.
const cashbackDialog = document.querySelector('[data-venue-cashback]');
if (cashbackDialog) {
    const key = 'mskba:venue-cashback:ack:' + cashbackDialog.dataset.venueCashback;
    let acknowledged = false;
    try { acknowledged = localStorage.getItem(key) === '1'; } catch { /* storage unavailable */ }
    if (!acknowledged) {
        window.setTimeout(() => {
            if (location.hash!==gameHash && !document.querySelector('dialog[open]:not([data-venue-inline-calendar])') && !cashbackDialog.open) cashbackDialog.showModal();
        }, 700);
    }
    // Dismissal is not acknowledgement: the offer may appear on the next visit.
    cashbackDialog.querySelector('[data-venue-cashback-close]')?.addEventListener('click', () => cashbackDialog.close());
    let cashbackOutside = false;
    cashbackDialog.addEventListener('pointerdown', event => { cashbackOutside = event.target === cashbackDialog; });
    cashbackDialog.addEventListener('pointerup', event => {
        if (cashbackOutside && event.target === cashbackDialog) cashbackDialog.close();
        cashbackOutside = false;
    });
    cashbackDialog.addEventListener('pointercancel', () => { cashbackOutside = false; });
    cashbackDialog.querySelectorAll('[data-venue-cashback-ack]').forEach(button => {
        button.addEventListener('click', () => {
            try { localStorage.setItem(key, '1'); } catch { /* storage unavailable */ }
            cashbackDialog.close();
        });
    });
}
