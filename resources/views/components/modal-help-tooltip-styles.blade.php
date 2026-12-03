@once
<style>
.modal-help-trigger {
  display:inline-flex;
  align-items:center;
  justify-content:center;
  vertical-align:middle;
  width:24px;
  height:24px;
  padding:0;
  margin-left:6px;
  border:1px solid var(--accent,#ed782c);
  border-radius:50%;
  background:transparent;
  color:var(--accent,#ed782c);
  font-family:inherit;
  font-size:13px;
  font-weight:700;
  line-height:1;
  cursor:help;
}
.modal-help-trigger:hover,
.modal-help-trigger[aria-expanded="true"] {
  background:var(--accent,#ed782c);
  color:var(--text-on-accent, #111);
}
.modal-help-trigger:focus-visible {
  outline:2px solid var(--accent,#ed782c);
  outline-offset:3px;
}
.modal-help-tooltip {
  position:absolute;
  z-index:4;
  box-sizing:border-box;
  width:max-content;
  max-width:min(300px, calc(100% - 24px));
  margin:0;
  padding:9px 12px;
  border:1px solid var(--line,#606772);
  border-radius:var(--radius-control,12px);
  background:var(--surface-raised,#292e35);
  color:var(--text,#f5f6f8);
  font-size:12px;
  font-weight:500;
  line-height:1.5;
  box-shadow:0 7px 24px var(--shadow-popover,#0004);
  pointer-events:none;
}
.modal-help-tooltip[hidden] {display:none;}
 </style>
@endonce
