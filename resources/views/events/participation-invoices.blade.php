@extends('theme::layouts.app', ['title' => 'Счета за участие', 'breadcrumbs' => array_merge(
    [['label' => 'Мероприятия', 'url' => route('events.index')]],
    $manage ? [['label' => $event->title, 'url' => route('events.show', $event->routeIdentifier())]] : [],
    [['label' => 'Счета за участие', 'url' => null]]
)])

@section('content')
<section class="section app-invitation">
    <div class="container app-invitation__container participation-management invoice-management">
        <header class="participation-management__heading">
        <h1>Счета за участие</h1>
        @if($manage)
            <p><a href="{{ route('events.show', $event->routeIdentifier()) }}">{{ $event->title }}</a></p>
        @endif
        <p>Учёт расчётов с организатором вне портала. Выставление счёта и отметка об оплате не списывают средства с кошелька и не оплачивают аренду.</p>
        </header>
        @if(session('status'))<p role="status">{{ session('status') }}</p>@endif
        @if($errors->any())<p role="alert">{{ $errors->first() }}</p>@endif
        <div class="panel app-invitation__panel participation-management__card">
            <h2>Сводка расчётов</h2>
            <dl class="invoice-management__totals">
                @foreach(['issued' => 'К расчёту', 'paid' => 'Получено (нетто)', 'outstanding' => 'Ожидается', 'refund_pending'=>'К возврату'] as $key => $label)
                    <div><dt>{{ $label }}</dt><dd>{{ number_format(($summary[$key] ?? 0) / 100, 2, ',', ' ') }} ₽</dd></div>
                @endforeach
            </dl>
        </div>
        @if($manage && $candidates->isNotEmpty())
            <p class="participation-management__record-actions"><a class="button {{ $mode === 'issue' ? 'primary' : 'secondary' }}" href="{{ route('events.participation-invoices.index', $event->routeIdentifier()) }}#invoice-composer">Выставить счета</a>
            @if($canRecalculate)
                <a class="button {{ $mode === 'recalculate' ? 'primary' : 'secondary' }}" href="{{ route('events.participation-invoices.index', [$event->routeIdentifier(),'mode'=>'recalculate']) }}#invoice-composer">Перевыставить все с перерасчётом</a>
                <a class="button {{ $mode === 'reissue' ? 'primary' : 'secondary' }}" href="{{ route('events.participation-invoices.index', [$event->routeIdentifier(),'mode'=>'reissue']) }}#invoice-composer">Перевыставить без перерасчёта</a>
            @else
                <a class="button {{ $mode === 'reissue' ? 'primary' : 'secondary' }}" href="{{ route('events.participation-invoices.index', [$event->routeIdentifier(),'mode'=>'reissue']) }}#invoice-composer">Перевыставить все</a>
            @endif</p>
            @include('events.partials.invoice-composer')
        @elseif($manage)
            <p>Нет участников, которым можно выставить счёт по актуальным условиям.</p>
        @endif
        @if($adjustments->isNotEmpty())
            <section class="panel app-invitation__panel participation-management__card">
                <h2>Доплаты и возвраты</h2>
                <p class="muted">Корректировки после перерасчёта. Деньги переводятся вне портала; отметка фиксирует уже выполненный расчёт.</p>
                @foreach($adjustments as $adjustment)
                    <article class="participation-management__record" style="display:block">
                        <h3>{{ $adjustment->delta_minor > 0 ? 'Доплата' : 'Возврат' }} №{{ $adjustment->id }} к счёту №{{ $adjustment->invoice_id }}</h3>
                        @if($manage)<p>Участник: {{ $adjustment->payer?->nickname ?: $adjustment->payer?->username ?: 'Участник №'.$adjustment->payer_user_id }}</p>@endif
                        <p><strong>{{ number_format(abs($adjustment->delta_minor)/100,2,',',' ') }} ₽</strong> · {{ match($adjustment->status) {'pending'=>$adjustment->delta_minor > 0 ? 'Ожидает доплаты' : 'Ожидает возврата','settled'=>'Расчёт подтверждён',default=>'Аннулировано'} }}</p>
                        <p>Итоговая доля: {{ number_format($adjustment->target_minor/100,2,',',' ') }} ₽ · {{ $adjustment->issued_at->format('d.m.Y H:i') }}</p>
                        @if($adjustment->settlement_note)<p>{{ $adjustment->settlement_note }}</p>@endif
                        @if($manage && $adjustment->status === 'pending')
                            <form class="invoice-management__settlement" method="POST" action="{{ route('events.participation-invoices.adjustments.settle',[$event->routeIdentifier(),$adjustment->public_id]) }}">
                                @csrf
                                <label class="check-label"><input type="checkbox" name="confirmed" value="1" required> {{ $adjustment->delta_minor > 0 ? 'Подтверждаю получение доплаты вне портала' : 'Подтверждаю, что возврат уже переведён вне портала' }}</label>
                                <label class="field-group">Примечание <input name="note" required maxlength="500"></label>
                                <button class="button primary" name="decision" value="settled" type="submit">{{ $adjustment->delta_minor > 0 ? 'Подтвердить доплату' : 'Подтвердить возврат' }}</button>
                            </form>
                            <form class="invoice-management__settlement" method="POST" action="{{ route('events.participation-invoices.adjustments.settle',[$event->routeIdentifier(),$adjustment->public_id]) }}">
                                @csrf
                                <label class="field-group">Причина аннулирования <input name="note" required maxlength="500"></label>
                                <button class="button secondary" name="decision" value="void" type="submit">Аннулировать корректировку</button>
                            </form>
                        @endif
                    </article>
                @endforeach
                {{ $adjustments->links() }}
            </section>
        @endif
        @forelse($invoices as $invoice)
            <article class="panel app-invitation__panel participation-management__card">
                <h2>{{ $invoice->event_title }} · №{{ $invoice->id }}</h2>
                @if($manage)<p>Участник: {{ $invoice->payer?->nickname ?: $invoice->payer?->username ?: 'Участник №'.$invoice->payer_user_id }}</p>@endif
                <p><strong>{{ number_format($invoice->amount_minor / 100, 2, ',', ' ') }} ₽</strong> · {{ $invoice->status->label() }}</p>
                <p>Выставлен {{ $invoice->issued_at->format('d.m.Y H:i') }}@if($invoice->settled_at) · Обновлён {{ $invoice->settled_at->format('d.m.Y H:i') }}@endif</p>
                @if($document = $invoice->terms_snapshot['document'] ?? null)
                    <h3>{{ $document['title'] }}</h3>
                    <p style="white-space:pre-wrap;overflow-wrap:anywhere">{{ $document['description'] }}</p>
                    <p style="white-space:pre-wrap;overflow-wrap:anywhere">{{ $document['payment_instructions'] }}</p>
                @endif
                @if($invoice->settlement_note)<p>{{ $invoice->settlement_note }}</p>@endif
                @if($invoice->status->value === 'paid')<p>Оплата вне портала подтверждена организатором.</p>@endif
                @if($manage && $invoice->status->value === 'issued')
                    @if($candidates->contains('id', $invoice->payer?->canonical()->id ?? $invoice->payer_user_id))
                        <p><a class="button secondary" href="{{ route('events.participation-invoices.index', [$event->routeIdentifier(), 'mode'=>'reissue','payer'=>$invoice->payer?->canonical()->id ?? $invoice->payer_user_id]) }}#invoice-composer">Перевыставить</a></p>
                    @endif
                    <form class="invoice-management__settlement" method="POST" action="{{ route('events.participation-invoices.settle', [$event->routeIdentifier(), $invoice->public_id]) }}">
                        @csrf
                        <label class="check-label"><input type="checkbox" name="received" value="1" required> Подтверждаю получение всей суммы вне портала</label>
                        <label class="field-group">Примечание (видно участнику) <input name="note" maxlength="500"></label>
                        <button class="button primary" name="decision" value="paid" type="submit">Отметить оплаченным</button>
                    </form>
                    <form class="invoice-management__settlement" method="POST" action="{{ route('events.participation-invoices.settle', [$event->routeIdentifier(), $invoice->public_id]) }}">
                        @csrf
                        <label class="field-group">Причина аннулирования <input name="note" required maxlength="500"></label>
                        <button class="button secondary" name="decision" value="void" type="submit">Аннулировать неоплаченный счёт</button>
                    </form>
                @endif
            </article>
        @empty
            <p>Счетов пока нет.</p>
        @endforelse
        {{ $invoices->links() }}
    </div>
</section>
@endsection
