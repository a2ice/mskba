<figure class="app-venue-court-scene" data-public-court-scene @if(isset($gameCourtId)) data-court-game-id="{{ $gameCourtId }}" data-court-network-enabled="{{ config('court-game.network_enabled', false) ? 1 : 0 }}" data-court-local-experiment="{{ config('court-game.local_experiment', false) && request()->routeIs('venues.courts.3d') ? 1 : 0 }}" @endif @if($staticScene ?? false) data-public-scene-static @endif @if($rotatingScene ?? false) data-public-scene-rotate @endif>
    <button type="button" class="app-venue-court-scene__expand" data-public-scene-expand aria-label="На весь экран" aria-expanded="false" hidden>
        <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M8 3H3v5M16 3h5v5M21 16v5h-5M8 21H3v-5"/></svg>
    </button>
    <div class="app-venue-court-scene__stage" data-stage>
        <span class="app-venue-court-scene__fallback" data-fallback>3D-модель зала / корта</span>
    </div>
    <span class="app-venue-court-scene__status" data-scene-status role="status"></span>
    @if(isset($gameCourtId))
        @php
            $courtData = app(\App\Modules\Venue\Application\Services\CourtGamePlayerData::class);
            $courtGamePlayer = $courtData->forViewer(auth()->user());
            if ($courtGamePlayer) {
                $courtGamePlayer['appearance'] = $courtData->courtAppearance(auth()->user());
            }
        @endphp
        <script type="application/json" data-court-game-players>{!! json_encode($courtGamePlayer ? [$courtGamePlayer] : [], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) !!}</script>
    @endif
    <script type="application/json" data-court-scene-config>{!! json_encode($preview['config'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) !!}</script>
</figure>
