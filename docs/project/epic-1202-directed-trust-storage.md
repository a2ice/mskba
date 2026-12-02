# Directed trust: inactive storage foundation (#1223)

References #1202, #1204, ADR PR #1219. This increment adds storage only: no route, API, controller, acceptance hook, block modification or authorization change. Existing shared team/section memberships remain authoritative in the current connection policy. No data migration/backfill, no trust grants on existing event membership.

A pair owner_user_id → trusted_user_id is unique and directed. Reverse pair is independent. A removed row is retained as a tombstone; a later invitation must not silently overwrite it. An event records action, actor (nullable on deletion), reason, source type/id, timestamp and an idempotency key scoped to the direction. Source IDs are opaque provenance, not a second invitation or participation record. Grant and ledger mutation must be one transaction when the writer is introduced. Storage is not an entitlement. The database prevents self-pairs, duplicate physical pairs and duplicate event keys; canonical identity invariants still require application logic.

PostgreSQL and SQLite supported; both enforce distinct physical users. Hard deletion of either endpoint cascades the edge and its history, so a social relation does not prevent account deletion. Soft deletion preserves records, but future active readers MUST deny access for deleted/blocked roots. This cascade retention choice is a proposal for privacy and deletion consistency; if a legal/audit retention rule is needed, agree on separate non-personal evidence before activation. Migration down refuses to remove nonempty tables.

Before activation:
- Implement canonical merge handling and recheck roots under deterministic locks, including alias collisions and self-edges after merges. Existing direct_message_blocks must continue to apply across aliases and suppress interpersonal grants; no new block list. Never reactivate removed trust simply because an account is restored or a block is removed.
- Resolve the policy for existing active trust on account deletion/restoration, and whether a fresh explicit invitation after manual removal requires additional explicit confirmation. Implement and test before exposing access.
- Add a transactional writer with validated invitation provenance, explicit acceptance and atomic two-direction creation. Regular joins are excluded. Preserve source history across retry, additional sources, cancellation and removal.
- Update the existing privacy lookup and indexed inverse lookup with matching directional semantics only after regression tests and dependency gate; do not touch the shared Invitation/Event/Notification code while #1145 is not accepted on dev.
- Reuse the established game_invitation_threads/game_invitation_recipients context instead of duplicating it. Game/team context trust policy remains distinct from the agreed event-organizer acceptance policy.

No active business behavior is delivered by this PR alone.

The production AdminForceDeleteUserHandler rejects unknown references even if the FK would cascade. The explicit UserForceDeletionPreflight plan now classifies trust edges and dependent provenance as disposable social data, and allows only the verified SET NULL actor FK for provenance belonging to unrelated edges. Real handler tests cover both directions and unrelated-event retention/anonymization on SQLite and PostgreSQL CI; no changes to protected business references. Free-text reasons must not contain personal identifying information before activating writers.
