# DEV integration and regression audit — 2026-12-08

Base: 25f33f71. Combine #1291, #1295 and #1298 with today's regression fixes in one DEV commit. Resolve the #1291/#1296 documentation conflict by retaining both sections; #1295 and #1298 merge cleanly, including their common test. The changes from #1292, #1294, #1296 and #1297 remain in the base.

## DEV evidence (read-only SSH from Dmitanium)
Venue 26, court 13, 2026-12-08 16:04 MSK: active; regular hours 07:00–23:59; effective legacy exception 18:30–19:00; no manual-hours overrides on that date. Full import stores available runs as court schedule exceptions. Those runs are not business opening hours. Public informational hours and open-now status now ignore only exceptions that exactly match complete applied snapshot evidence; parent exceptions and manual changes remain authoritative. Booking and quote logic is unchanged; no DB writes or source refresh triggered by this fix. Exact-match legacy records do not distinguish a manual edit identical to the imported record. Future redesign of storage provenance is separate.

## Regression corrections
- Public venue description and day cards: distinguish occupied and closed; retain independent occupancy percentages and preserve nonmatching real exceptions.
- Shared message hint below the entire bordered composer (outside the form) in all seven account conversation templates, using the same text inset (18px desktop / 14px mobile). Owner corrected the position before merge.
- Rental composer: attachment, context menu and submit aligned right with 12px gap; empty attachment filename takes no space.
- Cashback uses Modal 1.1.
- Schedule selection estimate then authoritative total, management compact sidebar and controls, red occupied states, server projection optimization.

## Verification
- Local PHP: 43 tests / 578 assertions green, including fully booked imported day, distinct exception and authoritative rental checks.
- Targeted JS and Vite build: green before final inset adjustment; rerun after final edits.
- Required GitHub CI and environment compare must pass on final integration HEAD before squash merge. Verify PostgreSQL, actual DEV deployment SHA and visual/functional acceptance separately.
- Production/main untouched. No source prices or venue records modified. Final invitation design and #1285 are not part of the three pending PRs; neither may be marked accepted without separate evidence.
