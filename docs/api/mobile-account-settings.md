# Mobile REST API — privacy, password and avatars (1242)

DEV base URL: https://dev.mskba.ru/api/v1. Swagger: https://dev.mskba.ru/backoffice/rest-api-explorer. JSON: https://dev.mskba.ru/backoffice/rest-api/openapi.json. Documentation access requires Backoffice permissions, API uses separate Bearer authorization. Login again for new token abilities privacy:read/write, password:write, avatars:read/write. Existing tokens retain previous access.

## Privacy

GET /me/privacy — data.privacy keyed by current server enum, each rule contains label, description, visibility, default_visibility, options (value/label), requires_distribution_consent, allowed_user_ids, allowed_users. Render dynamically; use options rather than hardcoding allowed modes. Currently 26 settings: discoverability, contacts, messages, group_invitations, wallet_transfer_requests, profile, avatar, profile_gender, profile_age, role_player, role_coach, role_referee, role_statistician, role_media, role_venue_related, role_organizer, player_characteristics, player_teams, player_sections, player_games, player_tournaments, coach_sections, media_materials, venue_venues, referee_events, statistician_events.

PATCH /me/privacy — example: {"privacy":{"messages":{"visibility":"my_connections"},"group_invitations":{"visibility":"selected_users","allowed_user_ids":[123]}}}. Partial update; omitted settings unchanged. For first-time setup (distribution_consent.requires_setup=true) explicitly submit all types; no implicit public defaults. Use current values to display a choice, not consent. If public distribution needs separate consent, display document_url and the chosen data types, and only after explicit acceptance submit distribution_consent=true and distribution_consent_version from GET. Server validates current legal version and records evidence, otherwise returns 422; never auto-accept. Existing legacy consent semantics unchanged. Response is same as GET. Neither messenger nor email notification preferences are modified by this endpoint. MY_CONNECTIONS only messages and group_invitations; uses existing access logic, no new trust grants.

GET /me/privacy/users?query=... — data array of eligible users (id/name/username), min 2 chars, max 15 results. Same discovery restrictions as Web. Use selected IDs for selected_users, at least one, up to 100. Other modes clear the list. Existing public profile mandatory minima and effective access rules stay unchanged.

## Password

PUT /me/password — {"current_password":"OldPass1!","password":"NewPass2!","password_confirmation":"NewPass2!"}. Omit current_password only if no password exists. Uses existing PasswordVO (6–255 chars, upper/lower Latin, digit, special, no boundary whitespace), canonical identity and existing change handler. 422 on wrong password or invalid confirmation; response message and requires_password_change=false. Does not introduce a new token revocation policy; follows the existing domain handler.

## Avatars

GET /me/avatars — data.avatar_url (absolute URL or null) and data.avatars (id, url, is_featured). Use GET /me profile.avatar_url for current display.
POST /me/avatars — multipart/form-data with file field avatar, JPEG/PNG/WebP ≤10 MiB and ≤6000×6000; 201 same data shape, uploaded image active. Server WebP normalization, max 3 (oldest removed on fourth).
PATCH /me/avatars/{avatar}/active — activate own image.
DELETE /me/avatars/{avatar} — delete own image (remaining active selected by handler).
Mutations return updated list. URLs follow current public storage architecture, not a new private-file authorization mechanism; visibility in other users' projections remains existing domain logic.

401 missing/invalid token, 403 blocked/insufficient scope, 404 missing/foreign avatar, 422 invalid payload/state, 429 throttled. See [OpenAPI](openapi-v1.json).

## Acceptance

Test privacy read/save and selected users, MY_CONNECTIONS only where allowed, no consent bypass, preservation of notification preferences, rejected invalid types, password wrong/current/new and temporary flag, avatar upload/activate/delete/foreign access; check actual dev deployment and Swagger.
