# Native Telegram polls — routing policy (#1320)

This is an internal read-only classification, not a new domain writer. No poll
automatically creates an account, admission, payment, invoice or participant
through this policy. Future writers must re-evaluate current conditions under
the appropriate domain locks and validate the specific user's eligibility and
current vote evidence.

| Path | Event conditions | Future action |
| --- | --- | --- |
| event_rsvp | Public future free event, confirmed time, no linked booking, no standalone game boundary | Existing event RSVP; child event-planning games unchanged |
| individual_application | Free standalone individual game accepting admissions | Pending application through existing game service, never automatic acceptance |
| cost_confirmation | Paid flag or nonzero cost, including individual games | Save intention; explicit current cost confirmation on portal before applying |
| team_portal | Standalone preformed-team game | Team selection and permission check on portal; personal vote not team membership |
| portal_only | Unconfirmed time, linked booking, unsupported or closed standalone recruitment, inconsistent primary/child games | Existing portal flow |
| unavailable | Private, deleted, draft/cancelled/completed, started, invalid date range | No automatic application |

Team routing takes precedence over cost routing because a personal vote
cannot identify a team. For paid events, the eventual UI must retain the
correct admission path after confirmation. No payment is implied.
This is conservative: booking flows remain portal-only until their
financial/admission boundaries are tested. Do not enable the native poll
publisher or receipt-to-RSVP dispatch merely because routing tests pass.

The previous RSVP writer remains restricted until #1339 is merged, then
the policy can be wired to the writer and game/application bridge.

## MVP vertical slice

The draft settings and published event edit form now persist the mode for new group publications. The first release intentionally limits native polls to public free trainings with confirmed time and no booking or games; other scenarios remain card-only. A publication job sends the card, then the poll; the receipt queues a separate RSVP job for a linked, ready account. Polls stop on start, cancellation/privacy/condition changes; no replacement generation or auto-account creation. Bounded early-send retry uses HTTP 503 rather than acknowledging unknown poll IDs in the 60-second plausible registration window. No poll is sent without explicit mode. A fake-API vertical regression covers draft selection, delivery, votes and closure; live DEV Telegram access, actual queue/worker and end-to-end testing remain required. Existing published group modes are not switched in place.

## Centralized integration checkpoint

No merges or deployments from epic #1320. Merge order is managed externally: #1336, #1327, #1322, #1332, then #1339 before #1341. The #1341 vertical test is now in tests/Feature/Telegram/NativeTelegramPollMvpTest.php, so the #1322 additions to EventFirstFunnelTest are not overwritten. JoinEventHandler/SetEventParticipationHandler must retain BOTH #1322 isClosed()/unexpired() invitation logic and #1339 same-status ownership revocation; keep after-commit notifications and existing validation. UpdateEventHandler must retain #1322 closure rejection and #1341 publication-mode forwarding. Event model must retain both closure casts/method and draft mode. Preserve all three PR additions to PG workflow and both specification sections. #1332 preliminary rental reference is NOT a booking; MVP excludes pending planned-event claims as well as confirmed/source bookings and section training. Temporary class existence compatibility check until #1332 lands; verify actual migration and linked claim scenario on combined branch, then simplify. Early receipt/worker re-read closure and sender eligibility; no automated invoices or game admissions. Existing portal and invitation operations remain authoritative. After integration rerun both complete CI and PG matrix, including closure, invitations, invoices, rental and native poll regression. No shared branch or external environment was changed.

## PostgreSQL and branch synchronization

Updated both Telegram branches against dev 20743b63d98351e606756fd5dbef663c3dc08842 after #1336/#1327. Preserved identifier namespace verification and existing Telegram RSVP checks; added the full native MVP, receipt and publisher suites to PostgreSQL 16/17. Added staging early-receipt retry, expired retry window, and late-vote rejection before remote stop tests. #1322/#1332 still pending; synchronize again with their actual merged changes and verify real schema cases. Fake Telegram and direct handler execution do not substitute for real Redis worker or live Telegram E2E.

## Final handoff

The authoritative continuation checklist, exact code SHAs, tests, provisioning blockers and acceptance criteria are in [HANDOFF.md](HANDOFF.md). Further work is transferred to the central MSKBA managing chat; no feature work, dev/main merge or deploy from this chat.
