@php
    $pricingEvent = $pricingEvent ?? null;
    $pricingPaid = (bool) old('is_paid', $pricingEvent?->is_paid ?? false);
    $pricingTotalAuto = (bool) old('total_cost_auto', $pricingEvent?->is_paid ? $pricingEvent->total_cost_auto : true);
    $pricingAuto = (bool) old('participant_cost_auto', $pricingEvent?->participant_cost_auto ?? true);
    $pricingTotal = old('total_cost', $pricingEvent?->total_cost_minor === null ? '' : number_format($pricingEvent->total_cost_minor / 100, 2, '.', ''));
    $pricingShare = old('participant_cost', $pricingEvent?->participant_cost_minor === null ? '' : number_format($pricingEvent->participant_cost_minor / 100, 2, '.', ''));
    $draftPricing = $draftPricing ?? false;
    $pricingDefault = $draftPricing ? '' : \App\Modules\Event\Application\Services\EventParticipationPricing::defaultComment(auth()->user());
    $pricingComment = $pricingEvent?->cost_comment ?? $pricingDefault;
    if ($draftPricing && $pricingComment === \App\Modules\Event\Application\Services\EventParticipationPricing::DEFAULT_COMMENT) $pricingComment = '';
@endphp
<div data-event-pricing-fields @if($draftPricing) data-draft-pricing @endif class="field-group" style="display:grid;gap:10px">
    <input type="hidden" name="is_paid" value="{{ $pricingPaid ? '1' : '0' }}">
    <label class="event-paid-toggle check-label" style="display:flex;align-items:center;gap:8px">
        <input type="checkbox" data-event-paid @checked($pricingPaid)> <span>Платное мероприятие</span>
    </label>
    <fieldset data-event-paid-inclusions style="border:0;padding:0;margin:0;min-width:0;{{ $pricingPaid ? '' : 'display:none;' }}" @if(!$pricingPaid) hidden disabled @endif>
        @include('components.event-cost-inclusion-fields', ['pricingEvent' => $pricingEvent])
    </fieldset>
    <div data-event-paid-fields style="display:grid;gap:12px" @if(!$pricingPaid) hidden @endif>
        <label class="field-group" style="display:grid;gap:8px;margin:0">
            <span>Общая стоимость мероприятия, руб.</span>
            <input class="form-control" type="number" name="total_cost" min="0.01" max="99999999.99" step="0.01" inputmode="decimal" value="{{ $pricingTotal }}" @disabled(!$pricingPaid) @required($pricingPaid)>
        </label>
        <input type="hidden" name="total_cost_auto" value="{{ $pricingTotalAuto ? '1' : '0' }}">
        <small data-event-total-hint class="muted"></small>
        <button type="button" class="button secondary" data-event-total-auto @if($pricingTotalAuto) hidden @endif>Рассчитать автоматически</button>
        <label class="field-group" style="display:grid;gap:8px;margin:0">
            <span>Стоимость участия, руб.</span>
            <input class="form-control" type="number" name="participant_cost" min="0.01" max="99999999.99" step="0.01" inputmode="decimal" value="{{ $pricingShare }}" @disabled(!$pricingPaid) @required($pricingPaid)>
        </label>
        <input type="hidden" name="participant_cost_auto" value="{{ $pricingAuto ? '1' : '0' }}">
        <button type="button" class="button secondary" data-event-price-auto @if($pricingAuto) hidden @endif>Рассчитать автоматически</button>
        <small data-event-price-hint class="muted"></small>
        <label class="field-group" style="display:grid;gap:8px;margin:0">
            <span>Комментарий к стоимости</span>
            <textarea class="form-control" name="cost_comment" style="font-size:14px;font-weight:400;line-height:1.5" rows="3" maxlength="2000" @disabled(!$pricingPaid)>{{ old('cost_comment', $pricingComment) }}</textarea>
        </label>
        @unless($draftPricing)
        <input type="hidden" name="save_cost_comment_default" value="0">
        <label class="check-label" style="display:flex;align-items:center;gap:8px">
            <input type="checkbox" data-event-cost-save-default @disabled(!$pricingPaid)> <span>Использовать этот комментарий по умолчанию</span>
        </label>
        @endunless
    </div>
    @error('total_cost') <small role="alert">{{ $message }}</small> @enderror
    @error('participant_cost') <small role="alert">{{ $message }}</small> @enderror
    @error('cost_comment') <small role="alert">{{ $message }}</small> @enderror
</div>
<script>
(()=>{
    const root=document.currentScript.previousElementSibling;
    const form=root.closest('form');
    const paid=root.querySelector('[name=is_paid]'),toggle=root.querySelector('[data-event-paid]');
    const area=root.querySelector('[data-event-paid-fields]');
    const inclusions=root.querySelector('[data-event-paid-inclusions]');
    const total=root.querySelector('[name=total_cost]'),share=root.querySelector('[name=participant_cost]');
    const totalMode=root.querySelector('[name=total_cost_auto]'),totalReset=root.querySelector('[data-event-total-auto]');
    const totalHint=root.querySelector('[data-event-total-hint]');
    const mode=root.querySelector('[name=participant_cost_auto]'),reset=root.querySelector('[data-event-price-auto]');
    const comment=root.querySelector('[name=cost_comment]'),save=root.querySelector('[name=save_cost_comment_default]');
    const saveToggle=root.querySelector('[data-event-cost-save-default]');
    const capacity=form.querySelector('[name=max_participants]');
    const hint=root.querySelector('[data-event-price-hint]');
    const draftMode=root.hasAttribute('data-draft-pricing');
    let appliedCapacity=capacity?.value;
    function refresh(){
        const enabled=paid.value==='1';
        toggle.checked=enabled;
        area.hidden=!enabled;
        area.style.display=enabled?'grid':'none';
        inclusions.hidden=!enabled;
        inclusions.disabled=!enabled;
        inclusions.style.display=enabled?'':'none';
        [total,share,comment,saveToggle].filter(Boolean).forEach(field=>field.disabled=!enabled);
        total.required=share.required=enabled;
        if(saveToggle)saveToggle.checked=save.value==='1';
        const totalAuto=totalMode.value==='1';
        totalReset.hidden=totalAuto;
        totalReset.style.display=totalAuto?'none':'';
        totalHint.textContent=totalAuto?'Авторасчёт: сумма выбранных расходов':'Общая стоимость задана вручную.';
        if(totalAuto&&enabled){
            const sum=[...inclusions.querySelectorAll('[data-cost-inclusion-row]')].reduce((minor,row)=>{
                if(row.querySelector('[data-cost-inclusion-value]').value!=='1')return minor;
                const raw=row.querySelector('[data-cost-inclusion-price]').value;
                return minor+(/^\d{1,8}(?:\.\d{1,2})?$/.test(raw)?Math.round(Number(raw)*100):0);
            },0);
            total.value=sum>0?(sum/100).toFixed(2):'';
        }
        const count=Math.max(1,Number(draftMode?appliedCapacity:capacity?.value)||10);
        const auto=mode.value==='1';
        reset.hidden=auto;
        reset.style.display=auto?'none':'';
        hint.textContent=auto?'Авторасчёт: общая стоимость / '+count+' участн.':'Стоимость участия задана вручную.';
        if(auto&&enabled){
            const value=Number(total.value);
            share.value=value>0?(Math.max(1,Math.round(Math.round(value*100)/count))/100).toFixed(2):'';
        }
    }
    toggle.addEventListener('change',()=>{paid.value=toggle.checked?'1':'0';refresh();});
    total.addEventListener('input',()=>{totalMode.value='0';refresh();});
    totalReset.addEventListener('click',()=>{totalMode.value='1';refresh();});
    inclusions.addEventListener('input',event=>{if(event.target.matches('[data-cost-inclusion-price]'))refresh();});
    inclusions.addEventListener('change',event=>{if(event.target.matches('[data-cost-inclusion-check]'))refresh();});
    if(draftMode)form.addEventListener('mskba:event-capacity-applied',event=>{appliedCapacity=event.detail.capacity;refresh();});
    else capacity?.addEventListener('input',refresh);
    share.addEventListener('input',()=>{mode.value='0';refresh();});
    reset.addEventListener('click',()=>{mode.value='1';refresh();});
    saveToggle?.addEventListener('change',()=>{save.value=saveToggle.checked?'1':'0';});
    form.addEventListener('mskba:event-pricing-restore',refresh);
    refresh();
})();
</script>
