{{-- Exact representative-specific rules from #1145 venue-detail.css blob ba773ac076f8bf57719e5b3846fcc11bdc38f781.
     Local to this specimen; do not overwrite the shared preview stylesheet. --}}
<style>
.app-venue-public-contacts .venue-public-representatives{display:grid;gap:12px;list-style:none;padding:0;margin:0;min-width:0}
.app-venue-public-contacts .venue-public-representatives__person{display:flex;align-items:center;gap:12px;min-width:0}
.app-venue-public-contacts .venue-public-representatives__avatar{width:44px;height:44px;flex:none;border-radius:50%;object-fit:cover;border:1px solid var(--line);background:var(--surface-raised)}
.app-venue-public-contacts .venue-public-representatives__identity{min-width:0;overflow-wrap:anywhere}
.app-venue-public-contacts .venue-public-representatives__role{font-size:14px;line-height:20px;color:var(--muted)}
/* Legacy venue detail: keep the actual public identity within the flex row. */
.venue-show-section .venue-public-representatives__person{min-width:0}
.venue-show-section .venue-public-representatives__identity{min-width:0;overflow-wrap:anywhere}
.venue-show-section .venue-public-representatives__avatar{flex:none;object-fit:cover}
</style>
