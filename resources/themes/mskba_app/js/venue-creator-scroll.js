// Keep the initial and final preview positions in document coordinates.
// The mobile preview docks only after its bottom summary has caught up.
export function resolveVenueDock({heroTop, initialTop, initialHeight, dockHeight, summaryHeight, endBottom, offset, reducedMotion = false}) {
    const range = Math.max(initialTop + 1, endBottom - dockHeight - summaryHeight);
    const progress = Math.max(0, Math.min(1, (offset - heroTop) / range));
    const p = reducedMotion ? (progress >= 1 ? 1 : 0) : progress;
    const trackTop = initialTop + (range - initialTop) * p;
    const modelHeight = initialHeight + (dockHeight - initialHeight) * p;
    return {progress, p, trackTop, modelHeight, groupHeight: modelHeight + summaryHeight, range};
}
