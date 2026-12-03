@once
<style>
/* Shared MSKBA Modal 1.1. Dark theme retains its native palette. */
.quick-event-dialog,.quick-event-auth{
    position:fixed;inset:0;margin:auto;transform:none;box-sizing:border-box;
    width:min(670px,calc(100vw - 24px));max-width:calc(100vw - 24px);
    max-height:90dvh;padding:0;overflow:hidden;color:var(--text,#f5f6f8);
    flex-direction:column;
}
.quick-event-auth{width:min(520px,calc(100vw - 24px))}
.quick-event-dialog:not([open]),.quick-event-auth:not([open]){display:none}
.quick-event-dialog[open],.quick-event-auth[open]{display:flex}
.quick-event-dialog--dark,.quick-event-auth--dark{
    border:1px solid var(--line,#59616c);border-radius:16px;
    background:var(--surface,#1d2027);box-shadow:0 22px 80px #0008;
}
.quick-event-dialog--dark::backdrop,.quick-event-auth--dark::backdrop{background:rgba(0,0,0,.65)}
.quick-event-dialog__heading{
    display:grid;grid-template-columns:16px minmax(0,1fr) 44px;
    align-items:center;gap:12px;padding:20px 22px;
    border-bottom:1px solid var(--line,#606772);
    flex:0 0 auto;cursor:grab;touch-action:none;user-select:none;
}
:is(.quick-event-dialog--dark,.quick-event-auth--dark)[open]>.quick-event-dialog__heading::before{
    content:"⠿";align-self:center;justify-self:center;
    font-size:1rem;line-height:1;color:var(--muted,#929aa4);pointer-events:none;
}
.quick-event-dialog__heading>div{min-width:0}
.quick-event-dialog__heading h2{font-size:clamp(20px,2vw,26px);line-height:1.3;margin:0;min-width:0;overflow-wrap:anywhere}
.quick-event-dialog__heading .quick-event-dialog__close{
    justify-self:end;width:44px;height:44px;padding:0;display:flex;
    align-items:center;justify-content:center;border:1px solid var(--line,#59616c);
    border-radius:12px;background:var(--surface,#1d2027);color:inherit;cursor:pointer;
}
.quick-event-dialog__close svg{width:20px;height:20px;fill:none;stroke:currentColor;stroke-width:2;stroke-linecap:round}
.quick-event-dialog>form{
    width:100%;display:flex;flex:1 1 auto;flex-direction:column;
    min-height:0;gap:0;overflow:hidden;
}
.quick-event-dialog__body,.quick-event-auth__content{
    display:grid;gap:16px;padding:20px 22px;min-height:0;
    flex:1 1 auto;overflow-y:auto;overflow-x:hidden;align-content:start;
}
.quick-event-dialog__body[hidden],.quick-event-dialog__actions>[hidden],.quick-event-dialog__mode[hidden]{display:none}
.quick-event-dialog__body h3,.quick-event-dialog__body h4{margin:0}
.quick-event-dialog__hint{font-size:14px;line-height:20px;margin:0;color:var(--muted,#adb3bb)}
.quick-event-dialog__field{display:grid;gap:8px;min-width:0}
.quick-event-dialog__field>span:first-child{font-size:14px;line-height:20px;font-weight:600}
.quick-event-dialog__field :is(input,select,textarea){
    box-sizing:border-box;width:100%;min-width:0;min-height:48px;
    border:1px solid var(--control-line,#707a86);border-radius:12px;
    padding:11px 12px;background:var(--field,#292e35);color:var(--text,#f5f6f8);
    font-size:16px;line-height:24px;
}
.quick-event-dialog__field textarea{min-height:112px;resize:vertical}
.quick-event-dialog__field [aria-invalid=true]{border-color:var(--danger,#ff9398)}
.quick-event-dialog__error{color:var(--danger,#ff9398);font-size:14px;line-height:20px}
.quick-event-dialog__field .select-control{position:relative;display:block;min-width:0;width:100%}
.quick-event-dialog--app .select-control>select{appearance:none;-webkit-appearance:none;padding-right:48px;cursor:pointer}
.quick-event-dialog--app .select-control>svg{
    display:block;position:absolute;right:16px;top:50%;transform:translateY(-50%);
    width:20px;height:20px;stroke:currentColor;stroke-width:1.8;fill:none;
    color:var(--muted,#adb3bb);pointer-events:none;
}
.quick-event-dialog--dark .select-control>svg{display:none}
@media(forced-colors:active){
    .quick-event-dialog--app .select-control>select{appearance:auto;-webkit-appearance:auto}
    .quick-event-dialog--app .select-control>svg{display:none}
}
.quick-event-dialog__game-toggle[hidden],.quick-event-dialog__field[hidden],.quick-event-dialog__hint[hidden]{display:none}
.quick-event-dialog__game-toggle{display:flex;align-items:center;gap:12px;min-height:44px;cursor:pointer;font-weight:600}
.quick-event-dialog__game-toggle input,.quick-event-dialog [data-event-pricing-fields] input[type=checkbox]{width:20px;height:20px;min-width:20px;min-height:20px;padding:0;margin:0;flex:none;accent-color:var(--accent,#ed782c)}
.quick-event-dialog [data-event-pricing-fields] .event-paid-toggle{justify-content:flex-start;min-height:44px;font-weight:600;gap:12px}
.quick-event-dialog__schedule-fields{display:grid;gap:16px;min-width:0;margin:0;padding:0;border:0}
.quick-event-dialog__schedule-fields[hidden]{display:none}
.quick-event-dialog__grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px}
.quick-event-dialog__schedule-buttons{display:flex;align-items:end;gap:8px;flex-wrap:wrap}
.quick-event-dialog__add-slot{width:48px;height:48px;min-width:48px;padding:0;display:grid;place-items:center}
.quick-event-dialog__add-slot svg{width:22px;height:22px;stroke:currentColor;stroke-width:2;stroke-linecap:round;fill:none}
.quick-event-dialog__availability{display:flex;gap:8px;flex-wrap:wrap;padding:12px;border:1px solid var(--line,#606772);border-radius:12px}
.quick-event-dialog__availability[hidden]{display:none}
.quick-event-dialog__availability button{padding:8px;border:1px solid var(--line,#606772);border-radius:8px;color:inherit;background:var(--field,#333)}
.quick-event-dialog__availability button.is-busy{border-color:var(--accent,#d59b56);opacity:.85}
.quick-event-dialog__slots{margin:0;display:grid;gap:8px;padding-left:22px}
.quick-event-dialog__slots li{display:flex;align-items:center;gap:10px;justify-content:space-between;border-bottom:1px solid var(--line,#555);padding:7px}
.quick-event-dialog__mode{display:grid;gap:10px;border:1px solid var(--line,#666);border-radius:12px;padding:12px}
.quick-event-dialog__mode legend{font-weight:600}
.quick-event-dialog__mode label{display:flex;gap:9px;align-items:flex-start;cursor:pointer}
.quick-event-dialog__mode input{margin-top:4px}
.quick-event-dialog__actions{
    display:flex;gap:8px;justify-content:flex-end;
    padding:16px 22px;flex:0 0 auto;flex-wrap:wrap;border-top:1px solid var(--line,#606772);
}
@media(max-width:530px){
    .quick-event-dialog__heading,.quick-event-dialog__body,.quick-event-dialog__actions,.quick-event-auth__content{padding-inline:16px}
    .quick-event-dialog__grid{grid-template-columns:1fr}
    .quick-event-dialog__actions :is(.button,.btn){flex:1 1 auto}
}
@media(max-height:400px){
    .quick-event-dialog__heading,.quick-event-dialog__actions{padding-block:8px}
    .quick-event-dialog__body{padding-block:12px}
}

/* Task 337: one canonical predictive venue field and native MSKBA map dialog. */
.quick-event-dialog__field>label{font-size:14px;line-height:20px;font-weight:600}
.quick-event-dialog__venue-selector{position:relative;min-width:0}
.quick-event-dialog__venue-selector>input[type=search]{padding-right:48px;appearance:none;-webkit-appearance:none}
.quick-event-dialog__venue-selector>input[type=search]::-webkit-search-cancel-button{display:none}
.quick-event-dialog__venue-clear{
    position:absolute;right:10px;top:50%;transform:translateY(-50%);
    width:26px;height:26px;padding:0;border:0;border-radius:50%;
    background:transparent;color:var(--muted,#6f7780);cursor:pointer;
}
.quick-event-dialog__venue-clear::before,
.quick-event-dialog__venue-clear::after{
    position:absolute;top:12px;left:5px;width:16px;height:2px;
    border-radius:2px;background:currentColor;content:'';
}
.quick-event-dialog__venue-clear::before{transform:rotate(45deg)}
.quick-event-dialog__venue-clear::after{transform:rotate(-45deg)}
.quick-event-dialog__venue-clear[hidden]{display:none}
.quick-event-dialog__venue-clear:hover{background:var(--surface-raised,#e8ebed)}
.quick-event-dialog__venue-results{
    position:absolute;z-index:20;top:calc(100% + 6px);left:0;right:0;
    max-height:min(42dvh,300px);overflow:auto;
    background:var(--surface,#fff);border:1px solid var(--line,#b6bec8);
    border-radius:12px;box-shadow:0 12px 36px #0003;padding:6px;
}
.quick-event-dialog__venue-results[hidden]{display:none}
.quick-event-dialog__venue-results>button{
    width:100%;display:grid;gap:3px;padding:10px 12px;border:0;border-radius:8px;
    text-align:left;color:var(--text,#1d2730);background:transparent;cursor:pointer;
}
.quick-event-dialog__venue-results>button:is(:hover,:focus-visible){background:var(--surface-raised,#edf0f2)}
.quick-event-dialog__venue-results small{color:var(--muted,#707781);font-size:13px}
.quick-event-dialog [data-event-rent-price-open][hidden]{display:none!important}
.quick-event-dialog [data-event-rent-price-open]{min-height:24px;font-size:14px;font-weight:500}
.quick-event-dialog__venue-map-link{
    justify-self:start;margin-top:0;padding:3px 0;min-height:44px;
    background:none;border:none;text-decoration:underline;text-underline-offset:3px;
    color:var(--accent,#b54e00);font:inherit;font-weight:600;cursor:pointer;
}
.quick-event-venue-map{
    box-sizing:border-box;position:fixed;inset:0;margin:auto;width:min(960px,calc(100vw - 24px));
    max-width:calc(100vw - 24px);max-height:90dvh;padding:0;overflow:hidden;
    color:var(--text,#1d2730);
}
.quick-event-venue-map:not([open]){display:none}
.quick-event-venue-map[open]{display:flex;flex-direction:column}
.quick-event-venue-map--dark{background:var(--surface,#1d2027);border:1px solid var(--line,#646a72);border-radius:16px}
.quick-event-venue-map__body{padding:16px;display:grid;gap:12px;flex:1 1 auto;min-height:0;overflow:auto}
.quick-event-venue-map__stage{position:relative;min-width:0}
.quick-event-venue-map__canvas{height:min(56dvh,540px);min-height:260px;width:100%;border:1px solid var(--line,#b3b3b3);border-radius:12px;overflow:hidden}
.quick-event-venue-map__toolbar{display:flex;justify-content:flex-start;align-items:center;min-height:0}
.quick-event-venue-map__toolbar>[hidden]{display:none}
.quick-event-venue-map__toolbar button{min-height:44px}
.quick-event-venue-map__preview{
    position:absolute;z-index:3;left:12px;bottom:12px;
    width:min(340px,calc(100% - 24px));
    max-height:calc(100% - 24px);overflow-y:auto;border-radius:14px;
    box-shadow:0 12px 36px #0004;
}
.quick-event-venue-map__preview[hidden]{display:none}
.quick-event-venue-map__preview>.mskba-venue-map-card{
    width:100%;
}
.quick-event-venue-map__fallback{display:grid;gap:6px}
.quick-event-venue-map__fallback[hidden]{display:none}
.quick-event-venue-map__fallback button{
    width:100%;min-height:44px;text-align:left;padding:8px 12px;
    border-radius:12px;border:1px solid var(--line);background:var(--surface);color:var(--text);
}
@media(max-width:540px){
    .quick-event-venue-map__canvas{height:48dvh;min-height:230px}
    .quick-event-venue-map__preview{left:8px;bottom:8px;width:min(340px,calc(100% - 16px))}
}


.event-preliminary-datetime__row{display:flex;align-items:center;gap:8px;min-width:0}
.event-preliminary-datetime__control{display:flex;align-items:center;flex:1;min-width:0;border:1px solid var(--line,#8996a6);border-radius:12px;background:var(--surface-raised,#f5f6f7);overflow:hidden}
.event-preliminary-datetime__control:focus-within{outline:2px solid var(--accent,#b54e00);outline-offset:1px}
.event-preliminary-datetime__control:has([aria-invalid=true]){border-color:var(--danger,#c52222)}
.event-preliminary-datetime__part{position:relative;flex:1 1 0;min-width:0}
.event-preliminary-datetime__part--date{flex:1.6 1 0}
.event-preliminary-datetime__part>input:is([type=date],[type=time]){display:block;width:100%!important;min-width:0!important;border:0!important;border-radius:0!important;box-shadow:none!important;background:transparent!important;outline:none!important;height:48px;min-height:48px;padding-inline:8px;font-size:16px;font-weight:400}
.event-preliminary-datetime__part>input::-webkit-date-and-time-value{text-align:left;min-width:0}
.event-preliminary-datetime__placeholder{position:absolute;inset:0;display:flex;align-items:center;justify-content:space-between;gap:4px;padding-inline:8px;color:var(--muted,#667382);font-size:16px;font-weight:400;line-height:1;white-space:nowrap;pointer-events:none}
.event-preliminary-datetime__placeholder svg{width:16px;height:16px;flex:none}
.event-preliminary-datetime__placeholder[hidden],.event-preliminary-datetime__part:focus-within>.event-preliminary-datetime__placeholder{display:none!important}
.event-preliminary-datetime__part:not(:focus-within):has(>.event-preliminary-datetime__placeholder:not([hidden]))>input{opacity:0}
@media(max-width:359px){.event-preliminary-datetime__placeholder{font-size:14px;padding-inline:5px}.event-preliminary-datetime__placeholder svg{width:14px;height:14px}}
@media(forced-colors:active){.event-preliminary-datetime__placeholder{color:GrayText}}
.event-preliminary-datetime__row>[data-draft-today]{flex:none;min-height:48px;white-space:nowrap}
.event-preliminary-datetime__row>[hidden]{display:none!important}
@media(max-width:639px){.event-preliminary-datetime__row{flex-wrap:wrap}.event-preliminary-datetime__control{flex:1 1 230px}}
</style>
@endonce
