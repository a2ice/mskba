# Public calendar server projection — 2026-12-08

Separate from the visual acceptance PR #1295.

## Evidence

DEV Basketpoint (venue 26, court 13): nine-date GET responded in 9.83s
with refresh_state=updated, and 6.00s on the same fresh snapshot
(refresh_state=cached). The public visit refresh status returned an empty
court map. This confirms that the current request path can perform an
external synchronous refresh; the exact missing source eligibility/configuration
condition has not been independently diagnosed. No environment/source flags changed.

Local deterministic Laravel/SQLite fixture with seven imported dates,
204 five-minute source slots per date and 30-minute native policy, nine-date
batch, no external HTTP refresh: before 9743.1ms, 310 SQL statements,
18 manual-tariff reads; after 1284.7ms, 226 statements, 2 manual-tariff reads.
These are individual local runs, not production latency or a percentile.

## Changes

- Reuse weekly/date tariff collections, pricing rule inputs and commission
  inputs for one bounded browsing request (calendar and rental search).
  No persistent cross-request server cache or stale prepared quote.
- Decode interval boundaries once per day; restrict FindSportGrid projection
  to overlapping source rows, retaining its exact cumulative price arithmetic,
  status precedence, scoped freshness and conservative unknown semantics.
  Invalid busy bounds remain conservative.
- Search invokes refresh once per bounded range; calendar already did.
- Existing detailed read, scope/visibility checks, booking/quote validation,
  day-level occupancy query limits and manual tariff precedence preserved.

## Tests

Regression compares status, price, selectable, stale, inquiry_allowed and
clock bounds of all nine batch dates with separate day responses (including
dates outside the source snapshot); asserts two manual-tariff queries per batch.
Focused suite: ExternalAvailabilitySnapshotRecorderTest, VenueRentalPreRequestTest,
VenueTariffGridTest and FindSportGridTest, 84 tests / 1266 assertions, passed
on isolated SQLite. Full CI and DEV timing after merge pending.

## Remaining

Determine exact visit-refresh eligibility for the applied DEV source and
confirm isolated Redis worker, source permissions and invalidation behavior.
Do not enable unknown integrations or weaken current stale/quote gates.
No production changes.
