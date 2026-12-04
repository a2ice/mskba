@php
    $range = match ($state ?? 'normal') {
        'past' => ['2026-11-01', '2026-11-30'],
        'single' => ['2026-12-01', '2026-12-01'],
        default => ['2026-12-01', '2026-12-31'],
    };
@endphp
<style>{!! file_get_contents(resource_path('css/compact-date-range.css')) !!}</style>
<main class="container" style="padding-block:24px">
    <div class="panel" style="max-width:280px;padding:16px">
        @include('components.compact-date-range', ['from' => $range[0], 'to' => $range[1], 'rangeRequired' => true])
    </div>
</main>
<script type="module">{!! file_get_contents(resource_path('js/components/compact-date-range.js')) !!}</script>
