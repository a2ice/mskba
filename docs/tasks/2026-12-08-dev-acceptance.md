# DEV acceptance follow-up — 08.12.2026
Base e8dfe305 (#1299). Owner feedback:
- Event management actions: single line, left aligned. Existing soft-delete policy intentionally unchanged: the organizer can hide past events unless related training or results prohibit it. No actual records deleted.
- Account venue schedule loads on mount and valid filter changes; no Show button. Cancel obsolete GET requests and do not write while authoritative refresh is running.
- Save state ends upon successful POST; refresh state is separate. Server projection loads manual hours, occupancy and tariff inputs once per bounded range; version, permissions, protection, locking and audit remain intact. Query-count regression covers 1 vs 31 days. Actual DEV save latency still needs measurement after deployment.
- Selected public slots receive fresh per-slot backend prices and an explicit price-change marker; drawer uses an accessible info icon with the previous estimate and confirmed total; no extra visible line inside a cell. Whole-rental calculation can differ from sum of individual slot prices without a tariff change, and is labeled separately. No inferred per-slot allocation.
- Local targeted PHP 5/90; JS and Vite rerun after final tooltip change. Full CI and DEV browser acceptance required.

- Management toolbar, date/court filters and parameter controls sticky beneath venue tabs; measured tab height and separate isolated grid stacking context. Dropdowns above the grid. Short landscape view avoids a viewport-covering sticky bar.
