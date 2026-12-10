import '../../../js/flash-banner-entry.js';
import '../../../js/message-submit-shortcut.js';
import $ from 'jquery';
import '../../../js/rental-conversation-read.js';
import { bindRentalInvoiceActions, bindInvoiceIssuanceFields } from '../../../js/rental-invoice-card.js';
bindRentalInvoiceActions(document);
document.addEventListener('DOMContentLoaded', () => bindInvoiceIssuanceFields());
import '../../mskba_app/js/cookie-consent.js';
import { initModalDragging } from '../../mskba_app/js/modal-dragging.js';
initModalDragging();
import '../css/pages/team-roster-save.css';
import '../css/pages/team-pending-invitations.css';
import '../css/pages/team-member-panels.css';
import '../css/pages/game-live.css';
import '../css/pages/game-qr-join.css';
import '../css/pages/notification-toasts.css';
import '../css/pages/event-wizard.css';
import '../css/pages/venue-create-wizard.css';
import '../css/pages/team-logo-presets.css';
import './features/venue-create-wizard.js';
import '../css/pages/event-wizard-mobile-actions-fix.css';
import '../css/pages/event-wizard-team-clear.css';
import '../css/pages/event-wizard-review-actions.css';
import '../css/pages/venue-activity.css';
import '../css/pages/venue-sidebar-layout.css';
import '../css/pages/venue-heading-polish.css';
import '../css/pages/venue-booking-status.css';
import '../css/pages/venue-ownership.css';
import '../css/pages/venue-ownership-admin.css';
import '../css/pages/venue-booking-policy.css';
import '../css/pages/venue-schedule-pricing-modal.css';
import '../css/pages/venue-pricing-reset-all.css';
import '../css/pages/player-character.css';
import '../css/pages/home-event-location-modal-regression.css';
import '../css/pages/sports-section-public.css';

window.$ = $;
window.jQuery = $;

const csrfToken = $('meta[name="csrf-token"]').attr('content');

$.ajaxSetup({
    headers: {
        'Accept': 'application/json',
        'X-CSRF-TOKEN': csrfToken,
    },
});

import './core/ui-handlers.js';
import './features/auth.js';
import './features/countdown.js';
import './features/account-confirmation-wizard.js';
import '../../mskba_app/js/contracts-workspace.js';
import '../../mskba_app/css/contracts-workspace.css';
import './features/account-privacy.js';
import './features/account-nickname.js';
import './features/account-wallet-bonus-grant.js';
import './features/account-telegram-link.js';
import './features/score-range.js';
import './features/player-character-generation-sync.js';
import './features/player-character-stage.js';
import './features/tooltips.js';
import '../../../js/components/compact-date-range.js';
import '../../../css/compact-date-range.css';
import './features/catalog-filter-defaults.js';
import './features/mobile-sidebar-navigation.js';
import './features/sticky-header.js';
import './features/context-navigation.js';
import './features/image-upload.js';
import './features/telegram-mini-app.js';
import './features/address-suggest.js';
import './features/entity-predictive-search.js';
import './features/venue-map.js';
import './features/venue-catalog.js';
import '../../mskba_app/js/venue-favorites.js';
import '../../mskba_app/css/venue-favorites.css';
import './features/team-catalog.js';
import './features/sports-section-catalog.js';
import './features/sports-section-recruitment-settings.js';
import './features/team-name-suggestion.js';
import './features/team-pending-invitations.js';
import './features/team-management.js';
import './features/team-member-card-details.js';
import './features/team-join-application.js';
import './features/venue-show.js';
import '../../../js/venue-visit-schedule-refresh.js';
import './features/venue-nearby.js';
import '../../mskba_app/js/venue-description-lightbox.js';
import '../../mskba_app/css/venue-description-rich.css';
import '../../mskba_app/js/venue-play-funnel.js';
import '../../mskba_app/js/event-quick-create.js';
import '../../mskba_app/js/quick-event-venue-selector.js';
import '../../mskba_app/js/event-draft-editor.js';
import '../../mskba_app/js/venue-favorite-main.js';
import './features/venue-heading-polish.js';
import './features/venue-activity.js';
import './features/venue-court-public-ui.js';
import './features/venue-court-admin.js';
import './features/venue-sidebar-layout.js';
import './features/venue-booking-status.js';
import './features/venue-booking-conversation.js';
import './features/venue-booking-requester-restriction.js';
import './features/venue-ownership-claim.js';
import './features/venue-schedule-form.js';
import './features/venue-pricing-reset-all.js';
import './features/event-create-form.js';
import './features/event-create-entrypoints.js';
import './features/event-wizard-state-restore.js';
import './features/event-wizard-venue-first-prep.js';
import './features/event-wizard-split-game-step.js';
import './features/event-wizard.js';
import './features/event-wizard-review-actions.js';
import './features/event-wizard-team-clear.js';
import './features/event-wizard-venue.js';
import './features/event-wizard-venue-first-order.js';
import './features/event-wizard-preset-entry.js';
import './features/event-wizard-copy.js';
import './features/standalone-game-create.js';
import './features/tournament-form.js';
import './features/tournament-application.js';
import './features/tournament-management.js';
import './features/tournament-check-in.js';
import './features/event-show.js';
import './features/event-social-wall.js';
import './features/game-shot-quick-action.js';
import './features/game-control.js';
import './features/game-lifecycle.js';
import './features/game-live.js';
import './features/standalone-game-recruitment.js';
import './features/game-qr-join.js';
import '../../../js/event-invitation-links.js';
import '../../../js/event-invitation-history.js';
import '../../../js/invitation-workspace-controls.js';
import './features/notification-toasts.js';
import { initActionToasts } from '../../mskba_app/js/action-toasts.js';
initActionToasts(document, window, { legacy: true });
import './features/coordination-form.js';
import './features/venue-selector.js';
import './features/venue-selector-metro.js';
import './features/venue-selector-metro-map-sync.js';
import './features/embedded-entity-preview.js';
import './features/site-summary.js';
import './features/home-flow.js';
import './features/home-hero-parallax.js';
import './features/home-event-venue-bridge.js';
import './features/home-venue-flow-fixes.js';
import './features/home-flow-navigation.js';
import './features/home-event-search-parameters.js';
import './features/home-event-location-v2.js';
import './features/home-event-location-metro-priority.js';
import './features/home-event-location-mini-polish.js';
import './features/home-event-date-range.js';
import './features/home-event-discovery-loader.js';
import './features/home-event-discovery-lifecycle.js';
import './features/reactions.js';
import './features/admin-action-modals.js';
import './features/admin-venue-bulk-actions.js';
import './features/admin-user-bulk-actions.js';
import './features/admin-venue-duplicates.js';
import './features/admin-acquisition-form.js';

import TomSelect from 'tom-select';
import 'tom-select/dist/css/tom-select.css';

document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('.predictive_select').forEach((select) => {
        new TomSelect(select, {
            create: false,
            maxItems: 1,
            placeholder: select.dataset.placeholder || 'Начните вводить...',
        });
    });

    document.querySelectorAll('.metro_select').forEach((select) => {
        const catalogMetro = select.hasAttribute('data-venue-geography-metro');
        new TomSelect(select, {
            create: false,
            ...(catalogMetro ? {
                openOnFocus: false,
                onDropdownOpen() {
                    if (!this.control_input.value.trim()) this.close();
                },
                onType(query) {
                    if (!query.trim()) this.close();
                },
            } : {}),
            placeholder: select.dataset.placeholder || 'Начните вводить станцию метро...',
            plugins: ['remove_button'],
            render: {
                option(data, escape) {
                    return metroOptionTemplate(data, escape);
                },
                item(data, escape) {
                    return metroItemTemplate(data, escape);
                },
            },
            onItemAdd() {
                window.setTimeout(() => {
                    this.setTextboxValue('');
                    this.refreshOptions(false);
                    this.close();
                    this.blur();
                }, 0);
            },
        });
    });
});

function metroStationName(text) {
    return String(text || '')
        .replace(/\s*\([^()]*\)\s*$/, '')
        .trim();
}

function metroColor(data) {
    const rawColor = String(data.lineColor || '#666666').trim();
    return /^(?:#|rgb|hsl)/i.test(rawColor) ? rawColor : `#${rawColor}`;
}

function metroOptionTemplate(data, escape) {
    const color = metroColor(data);
    const lineName = data.lineName
        ? `<span class="metro-option__line">${escape(data.lineName)}</span>`
        : '';

    return `
        <div class="metro-option">
            <span class="metro-dot" style="background:${color};"></span>
            <span class="metro-option__name">${escape(metroStationName(data.text))}</span>
            ${lineName}
        </div>
    `;
}

function metroItemTemplate(data, escape) {
    return `
        <div class="metro-option metro-option--selected">
            <span class="metro-dot" style="background:${metroColor(data)};"></span>
            <span class="metro-option__name">${escape(metroStationName(data.text))}</span>
        </div>
    `;
}

var header;
const HEADER_BACKGROUND_SCROLL_DISTANCE = 360;

function updateHeaderBackground() {
    header = header && header.length ? header : $('.site-header');

    if (!header.length) {
        return;
    }

    const progress = Math.min(window.scrollY / HEADER_BACKGROUND_SCROLL_DISTANCE, 1);
    header.css('--header-bg-alpha', progress.toFixed(3));
}

$(window).on('load resize', updateHeaderBackground);
$(window).on('scroll', updateHeaderBackground);

import './features/creation-access';
