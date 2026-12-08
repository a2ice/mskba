<section class="panel app-invitation__panel participation-management__card invoice-management__composer" id="invoice-composer">
    <h2>{{ $mode === 'reissue' ? 'Перевыставить счета' : 'Выставить счета' }}</h2>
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
        <p class="muted">Подстановки: @foreach(\App\Modules\Event\Application\Services\EventParticipationInvoiceComposer::TOKENS as $token)<code>{{ $token }}</code> @endforeach. Сумма подставляется из согласованных условий отдельно для каждого участника.</p>
        <div class="field-group"><label for="invoice-template-name">Сохранить шаблон (необязательно)</label><input id="invoice-template-name" class="form-control" name="save_name" value="{{ old('save_name', $editPlan['save_name'] ?? $selectedTemplate?->name) }}" maxlength="120" placeholder="Название шаблона"><small>Шаблон с таким же названием будет обновлён после подтверждения.</small></div>
        <h3>Получатели</h3>
        <p class="muted">Подтвердившие участие игроки. Оплаченные счета повторно не выставляются.</p>
        @php($ownerId = $event->organizerActor?->user?->canonical()->id)
        @foreach($candidates as $payer)
            @php($previous = $overview['invoices']->first(fn ($item) => in_array($item->payer_user_id, $payer->identityIds(), true) && in_array($item->status->value, ['issued', 'paid'], true)))
            <label class="check-label">
                <input type="checkbox" name="payer_ids[]" value="{{ $payer->id }}" @disabled($previous?->status->value === 'paid' || ($mode === 'issue' && $previous !== null) || ($mode === 'reissue' && $previous === null))
                    @checked(isset($editPlan) ? in_array($payer->id, $editPlan['payer_ids'], true) : ($onlyPayer ? $onlyPayer === $payer->id : ($payer->id !== $ownerId && ($mode === 'reissue' ? $previous?->status->value === 'issued' : $previous === null))))>
                <span>{{ $payer->nickname ?: $payer->username ?: 'Участник №'.$payer->id }} · {{ $previous?->status->label() ?? 'Счёт не выставлен' }}</span>
            </label>
        @endforeach
        @if($mode === 'reissue')
            <input type="hidden" name="cancel_previous" value="0">
            <label class="check-label"><input type="checkbox" name="cancel_previous" value="1" @checked(old('cancel_previous', $editPlan['cancel_previous'] ?? true))><span>Аннулировать предыдущие неоплаченные счета</span></label>
            <p class="muted">Если отключить, прежний счёт останется действующим, новый для этого получателя не будет создан. Оплаченные счета сохраняются.</p>
        @endif
        <button class="button primary" type="submit" @disabled($studio ?? false)>Предпросмотр счетов</button>
    </form>
</section>
