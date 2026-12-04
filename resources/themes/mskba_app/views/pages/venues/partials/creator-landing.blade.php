@php
    $venueCreationPromotions = ($studio ?? false) ? collect() : collect(app(\App\Modules\Promotions\Application\Queries\ResolveActivePromotions::class)
        ->forPlacement('venue_create'))->where('reward_code', 'venue_first_approval');
    $promotionDescriptions = $venueCreationPromotions->pluck('description')->filter();
@endphp
<section class="container venue-landing" data-venue-landing aria-labelledby="venue-create-heading">
    <div class="venue-landing__hero">
        <div class="venue-landing__copy">
            <h1 id="venue-create-heading">Регистрация <span>площадки</span></h1>
            @forelse($promotionDescriptions as $description)
                <p data-venue-hero-promotion>{{ $description }}</p>
            @empty
                <p>Добавь место, где играют в баскетбол — от одного корта до площадки с несколькими игровыми зонами.</p>
            @endforelse
            <div class="venue-landing__mobile-scene-slot" data-mobile-scene-slot aria-hidden="true"></div>
            <div class="venue-landing__summary"><strong data-scene-name>Игровая зона 1</strong><p data-scene-summary>Предпросмотр игровой зоны</p></div>
        </div>
    </div>
    <div class="venue-landing__track" aria-label="Предпросмотр игровой зоны">
        <div class="venue-landing__sticky" data-scene-sticky>
            <div class="venue-landing__glow" aria-hidden="true"></div>
            <div class="venue-landing__model" data-stage>
                <div data-fallback class="venue-landing__fallback">
                    <svg viewBox="0 0 300 170" width="100%" role="img" aria-label="Схема площадки"><path d="M22 104 102 151 278 63 198 16Z" fill="#426d76" stroke="#92b3b7" stroke-width="4"/><path d="M36 104 102 142 263 63 198 25Z M117 64 183 103" fill="none" stroke="#fff"/><path d="M36 104 65 122 99 104 70 87Z M263 63 234 46 201 64 230 82Z" fill="#d78b50" stroke="#fff"/></svg>
                </div>
            </div>
            <div class="venue-landing__dock-summary" data-dock-summary aria-hidden="true"><strong></strong><span></span></div>
            <span class="venue-landing__sr" data-scene-status role="status"></span>
        </div>
    </div>
    <div class="venue-landing__form panel">
        @if($studio ?? false)
            {!! \Illuminate\Support\Facades\View::file(resource_path('themes/mskba_app/views/pages/venues/partials/create-form.blade.php'), [
                'instance' => 'venue-page', 'useWizard' => true, 'studio' => true,
                'errors' => new \Illuminate\Support\ViewErrorBag(),
                'types' => $types, 'metros' => $metros, 'initialCourts' => $initialCourts,
                'courtAmenities' => $courtAmenities, 'commonAmenities' => $commonAmenities,
            ])->render() !!}
        @else
            @include('theme::pages.venues.partials.create-form', ['instance' => 'venue-page', 'useWizard' => true])
        @endif
    </div>
</section>
