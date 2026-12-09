<section class="panel app-invitation__panel participation-management__card">
    <h2>Предпросмотр счетов</h2>
    <p>Проверьте итоговый вид каждого счёта. Ничего ещё не отправлено.</p>
    @php($labels = ['issue'=>'Будет выставлен', 'replace'=>'Будет заменён', 'skip_paid'=>'Уже оплачен', 'skip_existing'=>'Прежний счёт остаётся действующим', 'skip_conflict'=>'Нужна проверка дублирующихся счетов', 'skip_missing'=>'Нет прежнего счёта','adjust'=>'Будет создана корректировка','void_adjustment'=>'Незавершённая корректировка будет отменена','skip_balanced'=>'Сумма уже соответствует расчёту','skip_adjustment_exists'=>'Корректировка уже выставлена'])
    @if(isset($plan['allocation']))
        <p>Распределяется {{ number_format($plan['allocation']['total_minor']/100,2,',',' ') }} ₽ на {{ count($plan['allocation']['player_ids']) }} подтверждённых игроков. Выбрано получателей: {{ count($plan['payer_ids']) }}.</p>
        <p class="muted">Новые суммы не изменяют первоначальные подтверждённые платежи. Возвраты и доплаты выполняются вне портала.</p>
    @endif
    @foreach($plan['rows'] as $row)
        <article class="panel app-invitation__panel participation-management__card">
            <p>{{ $row['payer_name'] }} · {{ $labels[$row['action']] }}</p>
            @if(isset($row['calculation']))
                @php($calculation = $row['calculation'])
                <p>Итоговая доля: {{ number_format($calculation['target_minor']/100,2,',',' ') }} ₽ · Получено (нетто): {{ number_format($calculation['paid_minor']/100,2,',',' ') }} ₽</p>
                @if($row['action'] === 'adjust')
                    <p><strong>{{ $calculation['delta_minor'] > 0 ? 'К доплате' : 'К возврату' }}: {{ number_format(abs($calculation['delta_minor'])/100,2,',',' ') }} ₽</strong></p>
                @elseif($row['action'] === 'replace')
                    <p>Прежний неоплаченный счёт: {{ number_format($calculation['previous_amount_minor']/100,2,',',' ') }} ₽</p>
                @endif
            @endif
            @if(in_array($row['action'], ['issue','replace'], true))
                <h3>{{ $row['document']['title'] }}</h3>
                <p><strong>{{ number_format($row['terms']['amount_minor'] / 100, 2, ',', ' ') }} ₽</strong></p>
                <p style="white-space:pre-wrap;overflow-wrap:anywhere">{{ $row['document']['description'] }}</p>
                @if($row['document']['payment_instructions'])<p style="white-space:pre-wrap;overflow-wrap:anywhere">{{ $row['document']['payment_instructions'] }}</p>@endif
            @endif
        </article>
    @endforeach
    @if($plan['save_name'])<p>Шаблон: {{ $plan['save_name'] }} (сохранится при подтверждении).</p>@endif
    <form class="participation-management__record-actions" method="POST" @unless($studio ?? false) action="{{ route('events.participation-invoices.apply', $event->routeIdentifier()) }}" @endunless>
        @unless($studio ?? false) @csrf @endunless
        <input type="hidden" name="preview_key" value="{{ $previewKey }}">
        <button type="submit" class="button primary" @disabled($studio ?? false)>Подтвердить и выставить</button>
        @unless($studio ?? false)<a class="button secondary" href="{{ route('events.participation-invoices.index', [$event->routeIdentifier(), 'mode'=>$plan['mode'], 'edit_preview'=>1]) }}">Назад к редактированию</a>@endunless
    </form>
</section>
