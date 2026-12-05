<figure class="app-venue-court-scene" data-public-court-scene>
    <div class="app-venue-court-scene__stage" data-stage>
        <span class="app-venue-court-scene__fallback" data-fallback>3D-модель зала / корта</span>
    </div>
    @if($preview['schematic'])
        <figcaption class="app-venue-court-scene__note">Схематичная модель. Некоторые параметры не указаны.</figcaption>
    @endif
    <span class="app-venue-court-scene__status" data-scene-status role="status"></span>
    <script type="application/json" data-court-scene-config>{!! json_encode($preview['config'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) !!}</script>
</figure>
