# #1388 — Preliminary account from Telegram poll

Owner decision: restore automatic account creation and RSVP for an unlinked voter. Distribution permission controls display of avatar, login/nickname, name, age and gender, not the underlying participation count. Internal processing needs a separate lawful basis and retention review.

## Increment 1 — private identity provisioning

Default-off feature, not invoked by the worker yet. Valid current explicit vote in the supported free training MVP is rechecked under identity/event/poll locks. Existing linked account is reused; blocked links and historical contacts are not claimed. New account is UNCONFIRMED, Telegram-chat origin, generated opaque username, empty profile, private-by-default via existing distribution setup requirement. No contact verification, authentication, user consent, avatar lookup, profile import or notification. First authenticated resolver reuses the TelegramAccount. Same-event vote marker prevents reprovisioning from those receipts after unlink/delete. Marker is deleted with the receipt projection; this is not a permanent global identity tombstone.

## Remaining before activation

- Complete scoped RSVP writer without granting general contextual privileges. Validate event and vote evidence under locks, keep capacity, ownership and existing policy.
- Check every participant/timeline/card/API/search presentation: no username, avatar, age/gender, raw IDs or link to a private profile; use generic participant label and aggregate count. Check authenticated onboarding/claim, including existing deletion/contact rules.
- Resolve deletion across different polls/events and retention/deletion policy; same-event marker alone is insufficient to prevent all resurrection. Check concurrency/lock order in real PostgreSQL, profile claim and revocation.
- Document advance notice, applicable processing basis and distribution consent; production remains disabled pending review. Feature remains inert until next increment wires it to queue, never enable on a live group merely because CI passes.
- Run tests and live DEV with explicit approved testers after #1385. No DEV or PROD runtime change in this increment.

## Increment 2 — scoped participation (pending CI)

Worker now invokes provisioning only for unknown voters with the default-off flag. Current vote and event terms are rechecked under locks; only a poll-created, still-private identity qualifies for the narrow RSVP path. Existing RSVP writer maintains capacity, ownership, timeline, rate limits; ordinary contextual readiness stays unchanged. Existing roster privacy is reused; social timeline and managed participant response hide unfinished identities. Prior retained provisioning markers block recreation across events, not just the original poll. This is not a permanent suppression mechanism after receipt deletion. Remaining: full privacy audit incl mobile/API/management rendering and consent after setup, deletion/retention across pruned receipts, PostgreSQL concurrency and live DEV. Feature remains off in all runtime environments. No production authorization.

## Increment 3 — presentation privacy follow-up

Event timeline and managed participant response now reuse effective PROFILE access for users under distribution enforcement, including after setup without permission; avatar continues through the existing independent projection. Existing legacy-user visibility semantics remain unchanged. Added historical timeline regression. Full retention, deletion policy and live acceptance still pending; default-off remains unchanged.

## Increment 4 — retained-vote deletion boundary and DEV deployment

Account deletion marks all retained votes of the released Telegram identities in the existing vote-linked marker table, in the same deletion transaction. Removing the original poll cannot permit another retained vote to recreate the account. No separate indefinite identity registry is introduced: once all retained votes are removed, an explicit new poll vote is a new participation request. Authenticated registration is unchanged. This retention boundary is a proposed policy for DEV acceptance; review advance notice, applicable processing basis and retention before enabling production. Added a deletion regression covering a second poll and a genuinely new vote after removal of retained votes. Fixed the confirmed Compose pipefail/grep early-close failure in the active DEV worker deployment checks. The scheduled-event compatibility template used by the active app now masks enforced private participant names and excludes private photo-tag candidates from public payloads; a guest-page regression is added. No theme redesign or unrelated UI changes. No production enablement.

## Follow-up — event-wide game participation

Publication, delivery and RSVP now use the existing EVENT_RSVP routing policy rather than the training-only MVP check. Ordinary free public games, trainings and legacy game-training events are supported, including event-first child games; standalone admissions, team recruitment and payment confirmation remain portal-only. Existing closed-event, rental and section guards remain. Regression: real game draft publication, unknown voter provisioning, revote/retraction without duplicates; linked training case preserved. No schema or runtime flag changes.
