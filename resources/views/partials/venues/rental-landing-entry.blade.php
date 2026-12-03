{{-- A stable entry to the existing commercial collection, not a second catalog. --}}
@if(request()->routeIs('welcome', 'homepage.original', 'venues'))
    @php($rentalLandingLink = app(\App\Modules\Content\Application\Services\VenueCatalogLandingNavigation::class)->publicLinkForSlug('rent/moscow'))
    @if($rentalLandingLink !== null)
        <a href="{{ $rentalLandingLink['url'] }}" data-venue-rental-entry>{{ $rentalLandingLink['label'] }}</a>
    @endif
@endif
