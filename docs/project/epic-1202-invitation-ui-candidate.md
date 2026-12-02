# Invitation entry UI Studio candidate — #1202

Revision 2, base 5c6c3886e4d269fee34c830bc236e6d2b9af49a2. Isolated case `invitation-entry` registered in UI Studio. No production routes, actual auth, payments, contact verification, messages, invitation mutations or shared components changed. Synthetic event fixture only, no user data. The local adapter demonstrates selection before auth, account choice, return after login, minimal introduction and result. "Подумаю" is conditional on context support; mutual trust is described only for the event-invitation fixture and is not granted by this UI. The real login, identity verification, legal texts/consent, acceptance and result must come from the approved domain contracts. Do not copy the demo adapter or demo legal checkbox into the product.

## Acceptance matrix — pending, not visually accepted

- All applicable published mskba_app design-theme slugs and snapshot hashes; 1440/768/390/360, keyboard/focus, touch targets, wrapping, contrast, overflow and 200% zoom.
- Guest/authorized, existing account, minimal new-account step, accept/decline/maybe, pending, expired, failure, loading; actual result semantics and optional first steps.
- Compare with UI Kit, verify no real requests or writes. Long sender/title, missing optional data, disabled and invalid states.
- Legacy code templates and TMA integration not demonstrated in this revision; mark blocked/not covered, not PASS. Separate adapted cases before their integration.
- Deploy only into the isolated Studio checkout for review; do not merge significant UI into dev before actual browser checks and owner acceptance of exact revision/source fingerprint/theme hash. Remote runtime/access and screenshot evidence not verified. No claim of working public URL before delivery.

Existing administrative invitation view and #1145 remain untouched. Reuse accepted candidate code (not a second implementation) after actual domain dependencies and owner acceptance; exact authorization/consent/recipient and state contracts remain backend gates.

Runtime compatibility: use Studio's required default `normal` state, plus a direct `accepted-new` specimen for optional first steps. The deployed Studio uses the independent `ui-preview` branch; copy only this candidate's case files and registry entry, preserving all other cases and assets. Theme freshness must be verified; a historical export cannot prove the current Filament design configuration.

Revision 2: visual refinement after r1 browser review; result heading is the actual action result, and the isolated page fills the viewport without background repetition. Recheck exact r2 fingerprint. Preliminary r1 local Chromium checks used actual exported Studio frames and assets, 3 theme slugs × 4 widths × 13 states; corrected keyboard emulation confirmed enter and heading focus in all three themes. No real account actions. Server snapshot exported 2026-11-21, not independently verified against current Filament settings; acceptance remains pending.
