            <section class="venue-r5-preview" data-scene-sticky aria-label="Предпросмотр игровой зоны">
                <div class="venue-r5-preview-top">
                    <span class="select-control" data-preview-picker hidden><select data-preview-zone aria-label="Активная игровая зона"></select><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg></span>
                    <button class="app-player-workspace__secondary venue-r5-fullscreen" data-preview-expand type="button" aria-label="На весь экран" aria-expanded="false">⛶</button>
                </div>
                <div class="venue-r5-preview-anchor" data-preview-anchor>
                    <svg data-court-placeholder viewBox="0 0 100 66" width="82" height="54" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="3" width="94" height="60" rx="4"/><path d="M50 3v60M3 19h18v28H3M97 19H79v28h18M3 9h6a24 24 0 0 1 0 48H3M97 9h-6a24 24 0 0 0 0 48h6"/><circle cx="50" cy="33" r="9"/><circle cx="21" cy="33" r="8"/><circle cx="79" cy="33" r="8"/></svg>
                    @if($courtEditor ?? false)
                        <div class="venue-r5-stage" data-stage><span data-fallback>3D-предпросмотр</span></div>
                        <span class="venue-landing__sr" data-scene-status role="status"></span>
                    @endif
                </div>
                <div class="venue-r5-camera">
                    <label class="venue-r5-camera-angle"><strong>Ракурс</strong><span>Высоко <input type="range" min="0" max="1" step=".01" value="0" data-camera-angle aria-label="Высота камеры"> Низко</span></label>
                    <label class="switch-label"><input type="checkbox" data-camera-auto checked><span>Автовращение</span></label>
                </div>
            </section>
