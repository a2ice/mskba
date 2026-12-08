@extends('theme::layouts.app')

@section('content')
<section class="section app-invitation">
    <div class="container app-invitation__container">
        <h1>Счета за участие</h1>
        @if($manage)
            <p><a href="{{ route('events.show', $event->routeIdentifier()) }}">{{ $event->title }}</a></p>
        @endif
        <p>Учёт расчётов с организатором вне портала. Выставление счёта и отметка об оплате не списывают средства с кошелька и не оплачивают аренду.</p>
        @if(session('status'))<p role="status">{{ session('status') }}</p>@endif
        @if($errors->any())<p role="alert">{{ $errors->first() }}</p>@endif
        <div class="panel app-invitation__panel">
            <h2>Сводка расчётов</h2>
            <p>Выставлено: {{ number_format($summary['issued'] / 100, 2, ',', ' ') }} ₽</p>
            <p>Получено: {{ number_format($summary['paid'] / 100, 2, ',', ' ') }} ₽</p>
            <p>Ожидается: {{ number_format($summary['outstanding'] / 100, 2, ',', ' ') }} ₽</p>
        </div>
        @if($manage && $candidates->isNotEmpty())
            <p><a class="button secondary" href="{{ route('events.participation-invoices.index', $event->routeIdentifier()) }}#invoice-composer">Выставить счета</a>
            <a class="button secondary" href="{{ route('events.participation-invoices.index', [$event->routeIdentifier(),'mode'=>'reissue']) }}#invoice-composer">Перевыставить все</a></p>
            @include('events.partials.invoice-composer')
        @elseif($manage)
            <p>Нет участников, которым можно выставить счёт по актуальным условиям.</p>
        @endif
        @forelse($invoices as $invoice)
            <article class="panel app-invitation__panel">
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
                    <form method="POST" action="{{ route('events.participation-invoices.settle', [$event->routeIdentifier(), $invoice->public_id]) }}">
                        @csrf
                        <label><input type="checkbox" name="received" value="1" required> Подтверждаю получение всей суммы вне портала</label>
                        <label>Примечание (видно участнику) <input name="note" maxlength="500"></label>
                        <button class="button primary" name="decision" value="paid" type="submit">Отметить оплаченным</button>
                    </form>
                    <form method="POST" action="{{ route('events.participation-invoices.settle', [$event->routeIdentifier(), $invoice->public_id]) }}">
                        @csrf
                        <label>Причина аннулирования <input name="note" required maxlength="500"></label>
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
