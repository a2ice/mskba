@if($invoiceOverview !== null)
<section class="panel app-event-edit__panel" id="participation-invoices">
    <h2>Счета за участие</h2>
    <p>Выставлено: {{ $invoiceOverview['count'] }} · Оплачено: {{ $invoiceOverview['paid_count'] }} · Ожидается: {{ $invoiceOverview['outstanding_count'] }} · Аннулировано: {{ $invoiceOverview['void_count'] }}</p>
    <p>Получено (нетто): {{ number_format($invoiceOverview['paid'] / 100, 2, ',', ' ') }} ₽ · Ожидается: {{ number_format($invoiceOverview['outstanding'] / 100, 2, ',', ' ') }} ₽ · К возврату: {{ number_format(($invoiceOverview['refund_pending'] ?? 0)/100,2,',',' ') }} ₽</p>
    @if($canIssueParticipationInvoices)
        <p><a class="button primary" href="{{ route('events.participation-invoices.index', $event->routeIdentifier()) }}#invoice-composer">Выставить счета</a>
        @if($invoiceOverview['can_recalculate'] ?? false)<a class="button secondary" href="{{ route('events.participation-invoices.index', [$event->routeIdentifier(), 'mode'=>'recalculate']) }}#invoice-composer">Перевыставить все с перерасчётом</a>
        @elseif($invoiceOverview['outstanding_count'])<a class="button secondary" href="{{ route('events.participation-invoices.index', [$event->routeIdentifier(), 'mode'=>'reissue']) }}#invoice-composer">Перевыставить все</a>@endif</p>
    @endif
    @forelse($invoiceOverview['invoices'] as $invoice)
        <p>№{{ $invoice->id }} · {{ $invoice->payer?->nickname ?: $invoice->payer?->username ?: 'Участник' }} · {{ number_format($invoice->amount_minor / 100, 2, ',', ' ') }} ₽ · {{ $invoice->status->label() }}
            @if($canIssueParticipationInvoices && $invoice->status->value === 'issued') · <a href="{{ route('events.participation-invoices.index', [$event->routeIdentifier(), 'mode'=>'reissue','payer'=>$invoice->payer?->canonical()->id ?? $invoice->payer_user_id]) }}#invoice-composer">Перевыставить</a>@endif
        </p>
    @empty
        <p>Счетов пока нет.</p>
    @endforelse
    <a class="button secondary" href="{{ route('events.participation-invoices.index', $event->routeIdentifier()) }}">Все счета и отметки об оплате</a>
</section>
@endif
