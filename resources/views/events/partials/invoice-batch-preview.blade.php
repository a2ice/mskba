<section class="panel app-invitation__panel participation-management__card">
    <h2>Предпросмотр счетов</h2>
    <p>Проверьте итоговый вид каждого счёта. Ничего ещё не отправлено.</p>
    @php($labels = ['issue'=>'Будет выставлен', 'replace'=>'Будет заменён', 'skip_paid'=>'Уже оплачен', 'skip_existing'=>'Прежний счёт остаётся действующим', 'skip_conflict'=>'Нужна проверка дублирующихся счетов', 'skip_missing'=>'Нет прежнего счёта'])
    @foreach($plan['rows'] as $row)
        <article class="panel app-invitation__panel participation-management__card">
            <p>{{ $row['payer_name'] }} · {{ $labels[$row['action']] }}</p>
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
