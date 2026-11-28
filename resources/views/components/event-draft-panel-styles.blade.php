<style>
.event-draft-panels{display:grid;gap:15px;min-width:0;position:relative}
.event-draft-panel{min-width:0;padding:0;scroll-margin-top:calc(var(--app-sticky-offset,var(--header-height,64px)) + 15px)}
.event-draft-panel__heading{display:flex;align-items:center;gap:12px;padding:16px;min-height:44px;cursor:pointer;list-style:none;border-radius:inherit}
.event-draft-panel__heading::-webkit-details-marker{display:none}
.event-draft-panel__heading-copy{display:grid;gap:4px;flex:1;min-width:0}
.event-draft-panel__title{font-size:20px;line-height:26px;font-weight:700}
.event-draft-panel__summary{font-size:14px;line-height:20px;overflow-wrap:anywhere}
.event-draft-panel__summary:empty,.event-draft-panel[open] .event-draft-panel__summary{display:none}
.event-draft-panel__status{color:var(--success)}
.event-draft-panel__status svg,.event-draft-panel__chevron{display:block;width:20px;height:20px;flex-shrink:0;stroke:currentColor;stroke-width:1.8;fill:none}
.event-draft-panel__chevron{color:var(--muted)}
.event-draft-panel[open] .event-draft-panel__chevron{transform:rotate(180deg)}
.event-draft-panel__body{display:grid;gap:20px;padding:16px;border-top:1px solid var(--line)}
.event-draft-panel :is(input,select,textarea){scroll-margin-top:calc(var(--app-sticky-offset,var(--header-height,64px)) + 15px);scroll-margin-bottom:calc(var(--event-draft-bottom-offset,0px) + 100px)}
.event-draft-panel__actions{display:flex;justify-content:flex-end}
.event-draft-panel__heading:focus-visible{outline:2px solid var(--accent);outline-offset:2px}
.event-draft-panel__body .quick-event-dialog__venue-results{z-index:11}
.event-draft-panel__body [data-event-rent-price-open]{min-height:44px;font-size:14px;font-weight:600}
.event-draft-panel :is(input,select,textarea)[aria-invalid=true]{border-color:var(--danger)}
.event-draft-panels [hidden]{display:none!important}
.event-draft-panels__footer{position:sticky;bottom:var(--event-draft-bottom-offset,0px);z-index:10;padding:12px 16px;display:flex;gap:12px;align-items:center;justify-content:space-between;background:var(--surface)}
.event-draft-panels__footer :is(.button,.btn){flex-shrink:0}
@media(max-width:1023px){.event-draft-panels[data-app-draft]{--event-draft-bottom-offset:calc(72px + env(safe-area-inset-bottom,0px))}}
@media(max-width:639px){.event-draft-panel__title{font-size:18px;line-height:24px}.event-draft-panels__footer{flex-wrap:wrap}.event-draft-panels__footer :is(.button,.btn){width:100%}}
</style>
