# 1355 — Identity merge: final agreed implementation

Issue #1355. Coordinated integration PR #1359 includes #1358 (verification
conversations), #1352 (account layout), and #1354 (profile moderation).
This document supersedes the earlier draft rules in git history.

## Agreed behavior

- Keep the primary account, its password, role and existing sessions. Revoke
  source-family passwords, remember cookies, API tokens and database sessions.
  The source remains a historical identity, not a physical session principal.
- Combine distinct contacts without losing verification. Normalize and
  deduplicate equal values, prefer verified records and the primary account.
  Keep soft-deleted duplicate history and one preferred primary contact.
  Distinct Telegram and VK provider IDs are retained on the root account,
  with the existing primary binding preferred. No mandatory re-verification
  or re-linking. Verified inherited contacts remain eligible for new sign-in
  and supported recovery. A source username alone is not a new sign-in
  identifier; the verified contacts are retained.
- Keep existing business relations and canonical identity history.
- Protect against removing the last usable sign-in route.
- Protected superadmin merge is only into the authenticated, confirmed
  superadmin's own root; requires explicit confirmation and a fresh check
  of their own permanent credential, with rate limiting, under merge locks.
  Source credential is not requested. SYSTEM and another superadmin cannot
  be absorbed; blocked status cannot be bypassed.
- Optional independent ownership confirmation conversations do not trigger
  automatic merge. Both close when a decision is saved and history remains.
  Only the source user sees the code; no code in staff view or broadcasts.

## Implementation and checks

Common transaction: UserIdentityMergeContacts, UserIdentityMergeAccessRevoker,
UserIdentityMergeAccessPolicy, ResolveUserDuplicateHandler. Physical session
provider and middleware reject revoked identities. Existing historic aliases
are not automatically revoked by the migration. Provider bindings are
preserved across new merges; newly inherited bindings are marked with
identity_merged_at. Earlier pending contact verification codes for source
records are cancelled, verified evidence is not discarded.

Filament duplicate resource has actions and reasons for unavailable merges,
comparison view, dedicated protected confirmation page, and separate
verification page. The confirmation page lists contacts and providers on
both sides. A POST form avoids keeping the current password in Livewire state.

Tests updated to reflect the final agreed policy. Targeted integration tests
cover contact consolidation, inherited authentication, stale physical sessions,
protected merge page and own-account confirmation, direction and incomplete
confirmation denial, and closing both dialogs on merge. Real browser/Reverb,
DEV smoke and PostgreSQL migration/CI remain required. No real user accounts
have been merged. Do not deploy production as part of this task.

## DEV acceptance correction (2026-12-10)

Protected POST completed the merge but returned HTTP 500 because URL generation
was outside Filament's active panel. Explicitly target the backoffice panel on
all success/failure redirects. Regression tests run the POST without an active
panel, including missing and incorrect confirmation.

Unread registration notices from absorbed identities are historical after
merging: mark them read, retain the rows and all other unread notifications.
Create one in-app identity.merged notice for the main account inside the
merge transaction, broadcast after commit. A delayed first-login listener must
not create a registration notification for an already absorbed identity.

DEV candidate 1 was already merged when the redirect failed. Do not retry
or modify that historical decision. No production changes.
