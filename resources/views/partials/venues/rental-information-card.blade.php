@if($informationCard)
<section class="app-rental-invoice-card rental-information-card" data-rental-information-card>
    <strong>{{ ['available' => 'Время свободно', 'booked' => 'Время занято', 'unknown' => 'Требуется уточнение'][$informationCard['outcome']] }}</strong>
    <p>{{ $informationCard['venue_name'] }} · {{ $informationCard['court_name'] }}</p>
    <p>{{ $informationCard['original']['interval'] }}</p>
    @if($informationCard['original']['price'] !== null)
        <p>Стоимость на момент уточнения: <strong>{{ $informationCard['original']['price'] }}</strong></p>
    @endif
    @if($informationCard['original']['action_url'])
        <a class="button primary btn btn--primary btn--sm" href="{{ $informationCard['original']['action_url'] }}">{{ $informationCard['original']['action_label'] }}</a>
    @endif
    @if($informationCard['alternatives'] !== [])
        <p><strong>Другие варианты</strong></p>
        @foreach($informationCard['alternatives'] as $alternative)
            <div class="rental-information-card__alternative">
                <p>{{ $alternative['court_name'] ?? $informationCard['court_name'] }} · {{ $alternative['interval'] }} · {{ $alternative['price'] }}</p>
                @if($alternative['action_url'])
                    <a class="button secondary btn btn--secondary btn--sm" href="{{ $alternative['action_url'] }}">{{ $alternative['action_label'] }}</a>
                @endif
            </div>
        @endforeach
    @endif
    <small>Уточнено {{ $informationCard['observed_at'] }}. Время не зарезервировано. Условия проверяются повторно.</small>
</section>
@endif
