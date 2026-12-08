{{-- Isolated candidate: fixture uses the public-day API shape, no product requests. --}}
<main class="container" style="padding-block:24px">
    <div data-schedule-studio-fixture data-state="{{ $state ?? 'normal' }}"></div>
</main>
@vite('resources/themes/mskba_app/js/schedule-studio/studio-fixture.js')
