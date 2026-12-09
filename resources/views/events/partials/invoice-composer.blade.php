<section class="panel app-invitation__panel participation-management__card invoice-management__composer" id="invoice-composer">
    <h2>{{ match($mode) {'reissue'=>'Перевыставить счета','recalculate'=>'Перерасчёт по фактическому составу',default=>'Выставить счета'} }}</h2>
    @if($mode === 'recalculate' && !empty($allocation))
        <p>Общая стоимость: <strong>{{ number_format($allocation['total_minor']/100,2,',',' ') }} ₽</strong> · Подтверждённые игроки: <strong>{{ count($allocation['player_ids']) }}</strong>.</p>
        <p class="muted">Доля считается по всему подтверждённому составу, в том числе по играющему организатору. Выбор получателей определяет только кому будут выставлены или скорректированы счета. Неотмеченные доли не перераспределяются. Организатор без прежнего счёта по умолчанию не выбран.</p>
    @endif
    @unless($studio ?? false)
        <form class="participation-management__form" method="GET" action="{{ route('events.participation-invoices.index', $event->routeIdentifier()) }}">
            <input type="hidden" name="mode" value="{{ $mode }}">
            @if($onlyPayer)<input type="hidden" name="payer" value="{{ $onlyPayer }}">@endif
            <label class="field-group">Шаблон
                <span class="select-control"><select name="template">
                    <option value="">Стандартный</option>
                    @foreach($templates as $saved)
                        <option value="{{ $saved->id }}" @selected($selectedTemplate?->id === $saved->id)>{{ $saved->name }}</option>
                    @endforeach
                </select>@include('account.partials.native-select-chevron')</span>
            </label>
            <button type="submit" class="button secondary">Загрузить шаблон</button>
        </form>
    @endunless
    <form class="invoice-management__editor" method="POST" @unless($studio ?? false) action="{{ route('events.participation-invoices.preview', $event->routeIdentifier()) }}" @endunless>
        @unless($studio ?? false) @csrf @endunless
        <input type="hidden" name="mode" value="{{ $mode }}">
        <div class="field-group"><label for="invoice-title">Заголовок</label><input id="invoice-title" class="form-control" name="title" value="{{ old('title', $template['title']) }}" maxlength="190" required></div>
        <div class="field-group"><label for="invoice-description">Содержание счёта</label><textarea id="invoice-description" class="form-control" name="description" rows="5" maxlength="3000" required>{{ old('description', $template['description']) }}</textarea></div>
        <div class="field-group"><label for="invoice-instructions">Реквизиты и инструкции по оплате</label><textarea id="invoice-instructions" class="form-control" name="payment_instructions" rows="3" maxlength="4000">{{ old('payment_instructions', $template['payment_instructions']) }}</textarea></div>
        <p class="muted">Подстановки: @foreach(\App\Modules\Event\Application\Services\EventParticipationInvoiceComposer::TOKENS as $token)<code>{{ $token }}</code> @endforeach. {{ $mode === 'recalculate' ? 'Сумма подставляется из фактической доли каждого игрока.' : 'Сумма подставляется из согласованных условий отдельно для каждого участника.' }}</p>
        <div class="field-group"><label for="invoice-template-name">Сохранить шаблон (необязательно)</label><input id="invoice-template-name" class="form-control" name="save_name" value="{{ old('save_name', $editPlan['save_name'] ?? $selectedTemplate?->name) }}" maxlength="120" placeholder="Название шаблона"><small>Шаблон с таким же названием будет обновлён после подтверждения.</small></div>
        <h3>Получатели</h3>
        <p class="muted">Подтвердившие участие игроки. {{ $mode === 'recalculate' ? 'Оплаченные счета сохраняются; разница оформляется отдельно.' : 'Оплаченные счета повторно не выставляются.' }}</p>
        @php($ownerId = $event->organizerActor?->user?->canonical()->id)
        @foreach($candidates as $payer)
            @php($previous = $overview['invoices']->first(fn ($item) => in_array($item->payer_user_id, $payer->identityIds(), true) && in_array($item->status->value, ['issued', 'paid'], true)))
            <label class="check-label">
                <input type="checkbox" name="payer_ids[]" value="{{ $payer->id }}" @disabled($mode !== 'recalculate' && ($previous?->status->value === 'paid' || ($mode === 'issue' && $previous !== null) || ($mode === 'reissue' && $previous === null)))
                    @checked(isset($editPlan) ? in_array($payer->id, $editPlan['payer_ids'], true) : ($onlyPayer ? $onlyPayer === $payer->id : (($payer->id !== $ownerId || ($mode === 'recalculate' && $previous !== null)) && ($mode === 'recalculate' || ($mode === 'reissue' ? $previous?->status->value === 'issued' : $previous === null)))))>
                <span>{{ $payer->nickname ?: $payer->username ?: 'Участник №'.$payer->id }} · {{ $previous?->status->label() ?? 'Счёт не выставлен' }} @if($mode === 'recalculate' && isset($allocation['shares'][$payer->id])) · {{ number_format($allocation['shares'][$payer->id]/100,2,',',' ') }} ₽ @endif</span>
            </label>
            @if(!($studio ?? false) && $mode === 'issue' && $previous === null && !$onlyPayer)
                <a class="button ghost" href="{{ route('events.participation-invoices.index',[$event->routeIdentifier(),'mode'=>'issue','payer'=>$payer->id]) }}#invoice-composer">Выставить индивидуально</a>
            @endif
        @endforeach
        @if(in_array($mode,['reissue','recalculate'],true))
            <input type="hidden" name="cancel_previous" value="0">
            <label class="check-label"><input type="checkbox" name="cancel_previous" value="1" @checked(old('cancel_previous', $editPlan['cancel_previous'] ?? true))><span>{{ $mode === 'recalculate' ? 'Заменять неоплаченные счета и незавершённые корректировки' : 'Аннулировать предыдущие неоплаченные счета' }}</span></label>
            <p class="muted">Если отключить, прежние незавершённые начисления останутся действующими. Оплаченные счета сохраняются.</p>
        @endif
        <button class="button primary" type="submit" @disabled($studio ?? false)>Предпросмотр счетов</button>
    </form>
</section>
