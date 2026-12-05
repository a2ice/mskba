// Keep the initial and final preview positions in document coordinates.
// The mobile preview docks only after its bottom summary has caught up.
export function resolveVenueDock({heroTop, initialTop, initialHeight, dockHeight, summaryHeight, endBottom, offset, dockPadding = 0, reducedMotion = false}) {
    const range = Math.max(initialTop + 1, endBottom - dockHeight - summaryHeight - dockPadding);
    const progress = Math.max(0, Math.min(1, (offset - heroTop) / range));
    const p = reducedMotion ? (progress >= 1 ? 1 : 0) : progress;
    const trackTop = initialTop + (range - initialTop) * p;
    const modelHeight = initialHeight + (dockHeight - initialHeight) * p;
    const paddingTop = dockPadding * p;
    return {progress, p, trackTop, modelHeight, paddingTop, groupHeight: modelHeight + summaryHeight + paddingTop, range};
}


/** r5.2 interpolates one live canvas between measured layout anchors. */
export function resolveVenueR5Dock({header,heroTop,heroHeight,tabsTop,heroAnchor,previewAnchor,expanded=false,reducedMotion=false}) {
    const clamp=n=>Math.max(0,Math.min(1,n));
    const progress=expanded||tabsTop<=header+1?1:clamp((header+36-heroTop)/Math.max(1,heroHeight+36));
    const eased=reducedMotion?(progress>.5?1:0):progress*progress*(3-2*progress);
    const rect=Object.fromEntries(['left','top','width','height'].map(key=>[key,Math.round(heroAnchor[key]+(previewAnchor[key]-heroAnchor[key])*eased)]));
    return {progress,rect};
}
