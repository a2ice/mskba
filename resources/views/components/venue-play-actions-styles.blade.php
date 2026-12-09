@once
<style>
.venue-play-actions{display:grid;grid-template-columns:max-content minmax(0,1fr);gap:10px 0}
.venue-play-actions__row{display:grid;grid-column:1/-1;grid-template-columns:subgrid;align-items:center;gap:14px;padding:12px;border:1px solid var(--line);border-radius:12px;background:var(--field)}
.venue-play-actions__row>.button{width:100%;min-height:44px;white-space:nowrap;justify-content:center}
.venue-play-actions__row>p{margin:0;color:var(--muted);font-size:14px;line-height:1.45;overflow-wrap:anywhere}
.venue-play-candidate-events{max-height:250px;overflow-y:auto;overscroll-behavior:contain}
@media(max-width:600px){
    .venue-play-actions{grid-template-columns:minmax(0,1fr)}
    .venue-play-actions__row{grid-template-columns:minmax(0,1fr);gap:6px;padding:10px}
    .venue-play-actions__row>.button{width:min(100%, 16.5rem);justify-self:start}
}
</style>
@endonce
