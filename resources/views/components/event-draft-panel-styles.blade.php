<style>
.event-draft-page .event-draft-notice{margin:16px 0 20px;padding:14px 16px;border:1px solid color-mix(in srgb,var(--accent,#b54e00) 45%,var(--line,#ddd));border-radius:14px;background:color-mix(in srgb,var(--accent,#b54e00) 10%,var(--surface,#fff));color:var(--text);font-size:14px;line-height:1.5}
.event-draft-panels{display:grid;grid-template-columns:minmax(0,1fr);gap:15px;min-width:0;position:relative;--draft-nav-height:58px;--event-draft-bottom-offset:12px}
.event-draft-nav{position:sticky;top:var(--app-sticky-offset,var(--header-height,64px));z-index:18;display:flex;align-items:center;gap:4px;min-width:0;max-width:100%;overflow-x:auto;scrollbar-width:none;padding:6px;border:1px solid var(--line);border-radius:12px;background:color-mix(in srgb,var(--surface) 94%,transparent);backdrop-filter:blur(12px);transition:top .28s cubic-bezier(.22,.61,.36,1)}
.event-draft-nav::-webkit-scrollbar{display:none}
.event-draft-nav a{display:flex;align-items:center;flex:none;min-height:44px;padding:8px 12px;border-radius:8px;font-size:14px;font-weight:600;white-space:nowrap;color:var(--muted);text-decoration:none}
.event-draft-nav a[aria-current=location]{color:var(--accent);background:var(--surface-raised)}
.event-draft-nav a:focus-visible{outline:2px solid var(--accent);outline-offset:-2px}
.event-draft-panel__body,.event-draft-panel__body .field-group,.event-draft-panel__body .select-control{min-width:0;max-width:100%}
.event-draft-panel__body :is(input:not([type=checkbox]):not([type=radio]):not([type=hidden]),select,textarea){box-sizing:border-box;min-width:0;max-width:100%;width:100%}
.event-draft-panel__body textarea.form-control{font-size:14px;font-weight:400;line-height:1.5}
@media (max-width:1023px), (pointer:coarse){.event-draft-panels[data-app-draft] .event-draft-panel__body textarea.form-control{font-size:16px}}
.event-draft-panel__body :is(label,.check-label):has(>input[type=checkbox]){display:flex;align-items:center;justify-content:flex-start;gap:8px;min-height:44px;font-size:14px;font-weight:500;line-height:20px;cursor:pointer}
.event-draft-panel__body :is(label,.check-label)>input[type=checkbox]{box-sizing:border-box;width:20px;min-width:20px;max-width:20px;height:20px;min-height:20px;max-height:20px;flex:0 0 20px;padding:0;margin:0;accent-color:var(--accent)}
.event-draft-panel__body :is(label,.check-label)>input[type=checkbox]+span{min-width:0;flex:0 1 auto}
.event-draft-schedule-grid{display:grid;grid-template-columns:minmax(0,2fr) minmax(0,1fr);gap:12px;min-width:0}
.event-draft-schedule-grid input:is([type=date],[type=time]){display:block;min-inline-size:0;inline-size:100%;font-weight:400}
.event-draft-schedule-grid input:is([type=date],[type=time])::-webkit-date-and-time-value{text-align:left;min-width:0}
.event-draft-schedule-grid .field-group{margin:0}
.event-draft-date-row{display:flex;align-items:center;gap:8px;min-width:0}
.event-draft-date-row input{flex:1 1 0;min-width:0;width:0!important}
.event-draft-date-row button{flex:0 0 auto;min-height:48px;white-space:nowrap;padding-inline:10px}
.event-draft-schedule-grid .select-control{display:block;width:100%}
.event-draft-schedule-grid .field-group>label{white-space:normal}
@media(max-width:639px){.event-draft-schedule-grid{grid-template-columns:minmax(0,1fr)}.event-draft-schedule-grid>.field-group{grid-column:1/-1}}
.event-draft-schedule-grid :is(input[type=date],input[type=time],select){height:48px;min-height:48px;max-width:100%;box-sizing:border-box!important}
.event-draft-panel{min-width:0;padding:0;scroll-margin-top:calc(var(--app-sticky-offset,var(--header-height,64px)) + var(--draft-nav-height) + 15px)}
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
.event-draft-panel__body{display:grid;grid-template-columns:minmax(0,1fr);gap:20px;padding:16px;border-top:1px solid var(--line)}
.event-draft-panel :is(input,select,textarea){scroll-margin-top:calc(var(--app-sticky-offset,var(--header-height,64px)) + var(--draft-nav-height) + 15px);scroll-margin-bottom:calc(var(--event-draft-bottom-offset,0px) + 100px)}
.event-draft-panel__actions{display:flex;justify-content:flex-end;align-items:center;gap:12px;min-width:0}
.event-draft-panel__actions>[role=alert]{margin:0;min-width:0;overflow-wrap:anywhere;text-align:right;color:var(--danger,#c52222);scroll-margin-top:calc(var(--app-sticky-offset,var(--header-height,64px)) + var(--draft-nav-height) + 15px);scroll-margin-bottom:calc(var(--event-draft-bottom-offset,0px) + 100px)}
.event-draft-panel__actions>[data-draft-apply]{flex-shrink:0}
.event-draft-panel__heading:focus-visible{outline:2px solid var(--accent);outline-offset:2px}
.event-draft-panel__body .quick-event-dialog__venue-results{z-index:11}
.event-draft-panel__body [data-event-rent-price-open]{min-height:44px;font-size:14px;font-weight:600}
.event-draft-panel :is(input,select,textarea)[aria-invalid=true]{border-color:var(--danger)}
.event-draft-panels [hidden]{display:none!important}
.event-draft-panels__footer{position:sticky;bottom:var(--event-draft-bottom-offset);z-index:10;padding:10px 12px;display:grid;grid-template-columns:minmax(0,1fr) auto minmax(0,1fr);gap:8px;align-items:center;background:var(--surface);min-width:0}
.event-draft-panels__footer>.event-draft-footer-actions{grid-column:2;grid-row:1;justify-self:center}
.event-draft-panels__footer>[role=alert],.event-draft-panels__footer>[role=status]{grid-column:1/-1;grid-row:2;min-width:0;margin:0;text-align:center;overflow-wrap:anywhere}
.event-draft-panels__footer :is(.button,.btn){flex-shrink:0}
@media(max-width:768px){
.event-draft-panels[data-app-draft]{--event-draft-bottom-offset:calc(var(--app-mobile-primary-height,72px) + 23px + var(--app-safe-area-inset-bottom,env(safe-area-inset-bottom,0px)))}
html[data-app-keyboard-open] .event-draft-panels[data-app-draft] .event-draft-panel :is(input,select,textarea){scroll-margin-bottom:24px}
.event-draft-panels:not([data-app-draft]){--event-draft-bottom-offset:calc(var(--mobile-primary-actions-height,72px) + var(--mobile-primary-stats-height,43px) + var(--modal-tray-height,0px) + var(--app-safe-area-inset-bottom,env(safe-area-inset-bottom,0px)) + 12px)}
}
@media(prefers-reduced-motion:reduce){.event-draft-nav{transition:none}}
@media(max-width:639px){.event-draft-panel__title{font-size:18px;line-height:24px}.event-draft-panel__actions{flex-wrap:wrap}.event-draft-panel__actions>[role=alert]{flex:0 0 100%;text-align:left}.event-draft-panels__footer{grid-template-columns:minmax(0,1fr)}.event-draft-panels__footer>.event-draft-footer-actions{grid-column:1}}

.event-draft-notice>p{margin:0}.event-draft-notice>ul{margin:8px 0 0;padding-inline-start:24px}
.event-draft-page .event-draft-notice[data-state=error]{border-color:var(--danger,#c52222);background:color-mix(in srgb,var(--danger,#c52222) 10%,var(--surface,#fff))}
.event-draft-page .event-draft-notice[data-state=success]{border-color:var(--success,#23834a);background:color-mix(in srgb,var(--success,#23834a) 10%,var(--surface,#fff))}
.event-draft-footer-actions{display:flex;justify-content:center;align-items:center;gap:8px;flex-wrap:wrap}
.event-draft-page .event-draft-notice[hidden]{display:none!important}
</style>
