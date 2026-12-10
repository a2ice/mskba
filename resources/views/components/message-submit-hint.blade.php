<small class="mskba-message-submit-hint">Ctrl / ⌘ + Enter — отправить</small>
@once
<style>
.mskba-message-submit-hint { display:block;font-size:11px;line-height:1.4;color:var(--muted,var(--text-muted,#737b85)); }
textarea[data-message-submit-shortcut]:is([hidden],:disabled) + .mskba-message-submit-hint { display:none!important; }
@media (max-width:1023px), (pointer:coarse) {
    .mskba-message-submit-hint { display:none!important; }
}
</style>
@endonce
