@php
    $selected = array_map('intval', $court['amenity_ids']);
    $environment = $court['environment'];
    $appThemeSelects = true;
@endphp
<fieldset class="venue-court-entry" data-court-entry data-index="0">
    <legend data-court-caption>{{ $court['name'] }}</legend>
    @include('venues.partials.initial-court-visual-fields')
</fieldset>
