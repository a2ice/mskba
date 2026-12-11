<div data-venue-rental-nav-anchor>
    <nav data-venue-rental-nav wire:ignore aria-label="Разделы аренды"
        class="venue-rental-nav">
        @foreach([
            'access' => 'Доступ и бронирование',
            'prices' => 'Минимальные цены',
            'tariffs' => 'Тарифная сетка',
            'limits' => 'Время и ограничения',
            'hold' => 'Удержание и оплата',
            'settlement' => 'Внешний холд и взаиморасчёты',
        ] as $key => $label)
            <x-filament::button type="button" size="sm" color="gray"
                data-rental-nav-target="{{ $key }}" :aria-current="$loop->first ? 'location' : null">
                {{ $label }}
            </x-filament::button>
        @endforeach
    </nav>
</div>
