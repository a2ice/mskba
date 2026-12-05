@php
    $venueCreationPromotions = ($studio ?? false) ? collect() : collect(app(\App\Modules\Promotions\Application\Queries\ResolveActivePromotions::class)
        ->forPlacement('venue_create'))->where('reward_code', 'venue_first_approval');
    $promotionDescriptions = $venueCreationPromotions->pluck('description')->filter();
@endphp
<section class="container venue-landing" data-venue-landing aria-labelledby="venue-create-heading">
    <div class="venue-landing__hero">
        <div class="venue-landing__copy">
            <h1 id="venue-create-heading">Регистрация <span>площадки</span></h1>
            <p class="venue-r5-lead">Добавьте баскетбольный зал или уличный корт на карту MSKBA.</p>
            <button type="button" class="app-player-workspace__primary venue-r5-cta" data-hero-cta>Начать регистрацию →</button>
        </div>
        <div class="venue-r5-hero-anchor" data-hero-anchor aria-hidden="true"></div>
        @if($promotionDescriptions->isNotEmpty() || ($studio ?? false))
            <aside class="venue-r5-bonus" data-hero-bonus>
                <span class="venue-r5-gift" aria-hidden="true"><svg width="25" height="25" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M4 10h16v10H4zM3 7h18v4H3zM12 7v13M12 7C3 7 6 0 12 7c6-7 9 0 0 0z"/></svg></span>
                <div><strong>Бонусы за добавление</strong>
                    @foreach($promotionDescriptions as $description)
                        <small data-venue-hero-promotion>{{ $description }}</small>
                    @endforeach
                    @if($studio ?? false)<small>После первой успешной модерации</small>@endif
                </div>
            </aside>
        @endif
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
    <div class="venue-r5-stage" data-stage>
        <div data-fallback class="venue-landing__fallback">
            <svg viewBox="0 0 300 170" width="100%" role="img" aria-label="Схема площадки"><path d="M22 104 102 151 278 63 198 16Z" fill="#426d76" stroke="#92b3b7" stroke-width="4"/><path d="M36 104 102 142 263 63 198 25Z M117 64 183 103" fill="none" stroke="#fff"/><path d="M36 104 65 122 99 104 70 87Z M263 63 234 46 201 64 230 82Z" fill="#d78b50" stroke="#fff"/></svg>
        </div>
    </div>
    <span class="venue-landing__sr" data-scene-status role="status"></span>
</section>
