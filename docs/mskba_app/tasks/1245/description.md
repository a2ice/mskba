# #1245 — Venue Creator / #1246

Candidate from dev 4d654ff3856bcb28ceb161b53a71038cb7d39112. Figma r4 + Scroll state 7:986, approved design.
Source of Three.js geometry: preview/1245-venue-court-scene, 7486f0bb805e4571d6066babee906e76f67b1607.
Public /venues/create retains existing app layout and auth gate, one POST, CSRF, existing address selection, rewards, photo warning, moderation and wallet dialog. Wizard uses the same form partial with an explicit page-only flag. No-JS retains all form fields. Steps: configuration, location, details, review. No hidden field disabling: dimensions remain canonical nullable values. Presets do not persist a separate code. Initial dimensions are optional and paired 1–200m; actual values preserved, not renderer clamps. Venue-level inheritance from #1246 is a separate model/design stage, not introduced by this candidate. No length > width constraint without an explicit format contract (3x3 and half are independent of number of hoops).
Scene: one lazy-loaded Three.js canvas, fixed polar angle, document scrolling, compact sticky model with warm side glows, horizontal auto-rotation only while docked; hover/focus/interaction pauses, reduced-motion suppresses automatic rotation. UI Studio fixture uses same component, no production requests; header in fixture is a schematic reference, real dev header remains unchanged.
Review: /uikit/venue-creator, widths 1440/768/390/360, normal/indoor/half, applicable published theme snapshots. Required checks: keyboard, low viewport, scroll position, all steps, multiple courts, dimensions, server errors, no-JS, wallet popup, guest authentication, reduced motion, WebGL fallback.
Main/production not included. Do not mark visual acceptance or deploy until verified.

## Mobile DEV acceptance follow-up
Owner's iPhone recording (04.12.2026) shows intermittent blank court frames before docking. Suspected resize/render timing and mobile viewport height changes. Move the mobile summary below a stable scene slot; only the scene docks. Use stable svh slot geometry, interpolate the camera polar angle to 80° (10° elevation) on mobile, retain desktop tilt, lock manual orbit to horizontal rotation. Keep the WebGL drawing buffer stable throughout scrolling; resize only for a real root width change and render in the same animation frame. Keep the same canvas and geometry, fit the visible frustum, and preserve reduced-motion and fallback. Verify real iOS Safari toolbar collapse/expand, forward/reverse scroll, touch, indoor and outdoor geometry after dev deploy; no visual acceptance claimed before that check.

## DEV acceptance — hero text and initial configuration
Heading: «Регистрация площадки». Use only the active venue-first-approval promotion description under the heading; no banner title or amount caption in the wizard. When no eligible description exists, retain the neutral hero introduction. The shared form's original notice and promotion banner remain available outside the landing (e.g. wallet popup). Initial and newly added wizard courts default to indoor/parquet; explicit old input and other callers' defaults are preserved. No changes to reward amounts, eligibility, or 3D scrolling from PR #1249.

## DEV acceptance — complete preview docking
Model and summary form one sticky group. Mobile retains the longer document scroll through the original model contraction distance; docking is reached only when the complete group's lower edge has arrived above the wizard. Preview starts below the header with 12px clearance at docking. The camera lowers from the initial elevated view to 10° elevation on all breakpoints over the same progress as the full group. Preserve the stable WebGL buffer and horizontal-only manual orbit. The existing summary in the hero remains a sizing/accessibility reference; the visual counterpart shares the sticky layer. Account for group height in wizard scroll margins and release sticky positioning when the mobile keyboard is open. Pure scroll geometry tests cover initial, previous (too early) threshold, final, continuous and reverse scroll, desktop and reduced motion. Physical-device retest pending.

## DEV acceptance — internal scene clearance and mobile header
The docked background starts at the real shared sticky header boundary. The 12px clearance is internal padding of the preview, not a transparent gap above it. Account for padding in the same scroll geometry and total sticky height; keep the prior final docking point and model position at that point. The docked background is opaque underneath the orange glow, so wizard controls cannot show through the clearance. Mobile primary header follows natural document scroll at widths up to 767px, with contextual bar sticky and live partial-height offsets; desktop reveal unchanged. Browser acceptance pending.

## DEV acceptance — compact preview, sticky steps and guest entry
Remove both visual summary banners (initial and docked). The warm background covers the entire hero and uses the same opaque palette for the docked model. Step navigation sticks directly below the model; field and step scroll offsets include measured tabs height. Keep the 12px internal clearance, stable WebGL buffer, gradual lowered camera and reduced motion. The App-theme guest GET now renders the wizard, while other creation gates and the legacy theme retain the existing contract. On final confirmation only, preserve the current multipart form in a tab-scoped browser draft (including optional photo), open the existing AuthDialog and return to the exact URL. Restore the review step after login/registration/onboarding, require explicit final confirmation again; never publish or send an unauthenticated create request. The draft expires after 30 minutes and is cleared after successful save; storage errors prevent navigation and explain the issue. Server-side auth, permissions and validation remain authoritative. Browser/real-device acceptance pending.


## r5.2 — approved local configurator / stage A: data contract

The owner approved the standalone HTML r5.2 on 05.12.2026. Target dev first; creation before editing. The existing public wizard, authorization, location, moderation and reward workflow remain authoritative. Do not copy the demo as a standalone portal page.

Persistence per VenueCourt: existing name/environment/hoops_count/surface_type/length_meters/width_meters remain canonical. New nullable ceiling_height_meters (2–30m for indoor), marking_condition (existing NONE/PARTIAL/GOOD enum, per court; existing venue-level characteristic not overwritten), visual_settings (strict allowlist, snake_case): surface_color, line_color, key_fill, key_color, center_fill, center_color, mount, board, mount_color, padding, wall_color, windows, wall_pads. Null/absent means unknown, not a confirmed false/default. No backfill. Outdoor strips indoor-only attributes and rejects wall/ceiling mount. Disabled marking/zone-fill controls may retain a user's color preference; renderer must respect marking and hoop count.

Existing amenity_ids remain canonical for net (hoop-nets), fence, lights (lighting), bench (team-benches/benches by environment), stands, scoreboard, inventory (equipment), ventilation, heating; use active court-scoped amenities and existing applicability constraints. Camera, auto rotation, sizePreset and UI state are not persisted. No duplicate amenity flags. Renderer preview defaults must not silently become confirmed facts on legacy courts. Prior venue-level marking can be shown as an explicitly inherited value in a future read adapter, not copied into all courts.

Stage A only: additive migration, creation validation and persistence, regression coverage. No UI, edit endpoints, public API projection, moderation semantics or production deployment changed. Stage B: map r5.2 to existing Blade/JS/CSS and UI Studio, use real form names, preserve auth draft, existing fields and no-JS path, test on dev. Stage C: edit venue/court with existing permissions and moderation, then reusable public 3D preview. Content update pending verified merge/release.

## 2026-12-05 — r5.2 integration candidate (creation first)

- Data contract: PR #1263, merged to dev at 5eed93702c7a1b98970556ae26c0ff425ace9f5b; nullable per-court ceiling height, marking condition and visual settings. Existing records remain unknown, no artificial backfill.
- Integrate the approved r5.2 HTML into the existing venue creation POST, not a separate demo submission. Existing address, authentication draft, photo, validation and moderation paths retained. Editing is explicitly the next separate stage.
- Real renderer, eight original WebP textures (112142 bytes, byte-for-byte identical to approved r5.2 HTML), independent camera controls, split view and mobile single-column behavior. Existing amenity IDs and defaults preserved; extra equipment not represented in geometry remains form metadata.
- UI Studio venue-creator revision 3 with source fingerprint; local preset themes, not a live Filament snapshot.
- Local PHP regression: 3 tests, 49 assertions. JS regression: 7 existing and 2 new scroll tests. Vite production build successful after final source changes. Integrated browser and actual mobile Safari acceptance remain separate gates. Do not merge the UI candidate into dev before visual verification.
- No production release, no public API or editing implementation in this stage. Generated build files remain outside this source commit.

## 2026-12-05 — r5.3: wall finishes and court banner

- Extend the existing per-court JSON allowlist; no second migration/backfill. Canonical wall IDs: long_1 (base), long_2, end_1, end_2. Each wall may use a single color or two colors separated by a height percentage (bottom share 1–99). Other walls inherit the first unless explicitly overridden; inherited walls are not persisted as duplicated values. Legacy wall_color remains readable as the base fallback.
- Windows are real openings only on the two longitudinal walls. Their top remains 15% below the ceiling, with the original translucent panes. The wall split is applied to geometry around the openings, not across the panes.
- One optional banner per indoor court: text (up to 120 characters, background/text color) or image, wall choice and dimensions in metres. Default placement is horizontally centered in the available wall area below windows. Validate against known wall dimensions; unknown physical dimensions retain the existing preview convention. Images are JPEG/PNG/WebP ≤5 MB, normalized to WebP ≤1024 px and stored separately as court_banner media (not gallery or inline JSON). Retain images in the existing browser-local auth draft. The create response reports optional upload failures without inviting duplicate venue creation.
- New wall/banner controls are unavailable outdoors; no new public projection or edit/replacement/deletion flow in this creation increment. Editing and management authorization remain the next stage.
- UI Studio revision 4 is a candidate, not an accepted production revision. Existing venue creation workflow and release gates remain in force.


## r5.4 — transparent banner background

Both text and image banners support background_mode solid/transparent. Legacy banners without the field keep their solid background (white for legacy images). For transparent mode the color control is hidden and the stored background color omitted. The canvas and Three.js material preserve alpha; PNG/WebP uploads retain alpha through the existing WebP normalizer. JPEG or opaque images remain opaque; this is not automated background removal. No migration needed. Creation first; edit/public projection remain later stages.


## r5.5 — dev visual acceptance corrections
- Hero/moving scene above the page header and tabs, bonus remains above scene; docked canvas remains below tabs. Remove the local isolation stacking context only for the enhanced creator.
- Segment captions fit one line, color controls retain the same 48px height as adjacent native inputs (not whole labeled row).
- Placeholder three times wider on desktop and compact responsive on mobile; fade remains unchanged.
- Desktop split view uses remaining dynamic viewport height minus visible header, tabs and spacing; camera projection centers court bounds vertically. Camera auto switch aligned with slider line. Stacked mobile layout retained. No data or production changes.


## r5.6 — center court logo
Separate alpha-aware floor decal and optional circular background, diameter in metres, scale 25–300%, rotation ±180°, optional circle clipping. PNG/WebP/JPEG up to 5 MB normalized via existing media service into court_center_logo. SVG is not accepted until a safe rasterization pipeline exists. Existing courts remain unchanged; no migration. Create before edit.


Account court edit: reuse creation field partial, preview and renderer in existing authorized PUT form; retain alias, order, descriptions, booking permissions and amenities. Legacy flat clients remain supported. Explicit visual-save checkbox prevents persisting preview defaults for legacy courts unless selected or a visual option is changed. Existing media can be retained or replaced; previous media is soft-deleted on replacement. No production changes.


## r5.7 — public read-only court scene
Selected court only, above characteristics in About. Reuse shared Three.js renderer, fixed lowest camera angle, manual horizontal rotation, no auto rotation, lazy load near viewport, compact 125–240px height. Project stored visual configuration and court media without altering gallery, permissions or API routes. Legacy court with known type gets a labelled schematic; unknown type has no scene. No migration or production release.


## r5.8 — compact public About and marking colors
Public court summary: scene and borderless compact facts side by side when section width >=600px, stacked below. Surface first word, Колец, Доступ = paid/free, Стоимость = whole-court effective price in rubles per actual step (no fractional display); no approval or booking-access duplicate or separate base-price labels. Booking and tariff data unchanged. Shared renderer uses non-reflective unlit marking materials, preserves selected colors independent of angle, and omits the center stripe beneath a filled central circle or solid logo background. No DB changes.


## r5.9 — public court summary refinement
Public scene only: elevation 20° instead of 10°, larger display (54% column, max 300px tall, projected bounds fit). Center compact facts in two rows (3+3 or 4+4 where all facts available; narrow fallback). Remove price entirely from summary, keep paid/free and all actual booking policies and pricing elsewhere. Remove schematic caption per owner request; underlying schematic flag retained. No create/edit camera changes or database changes.


## r6.0 — selective markings, bench orientation and public scene
- Bench placement long/short/both; the existing amenity controls presence. Short-end benches flank the hoop support, one pair at each end of a full court. Existing configuration without a position remains long.
- Center circle none/outline/filled; both outline and filled interrupt the halfway stripe. No circle means no circular outline or fill. Independent three-point and key marking controls with separate key fill; no markings still overrides these controls. Legacy center_fill remains supported; no migration.
- Shared floor texture uses a non-reflective unlit material, with modest fixed dimming when indoor lights are off, to avoid angle-dependent changes. Walls and equipment retain lighting and external shadow.
- Public scene auto-rotates while visible; hover, manual interaction, keyboard focus and reduced-motion preference pause rotation. Touch resumes after 900ms. Scale fits the entire rotation envelope rather than changing per azimuth; no need to overlap the facts. Native fullscreen dialog with close/Escape and the same canvas. Creation/edit controls retained.

## r6.0 — fullscreen viewport positioning fix
- Reset the shared dialog centering transform and translation on the fullscreen court dialog only. Explicit viewport width and dynamic height (vh fallback), zero radius and shadow, stage fills the dialog. Preserve native top layer, safe-area close button, focus restore and existing renderer. No shared modal changes or migration.
- Isolated Chromium reproduction with project positioning declarations confirmed the previous half-width/half-height offset and corrected full viewport bounds after scrolling at 360×640, 390×844, 844×390, 768×1024 and 1440×900; close button remains visible and Escape closes. Real iPhone Safari acceptance pending; no claim of deployed browser verification.

## 09.12.2026 — улучшение качества 3D

Продолжение: [660](../660/description.md), PR #1327. Буфер WebGL соответствует реальному stage, с ограничением физического разрешения; анизотропная фильтрация пола и декали, новые логотипы нормализуются до 2048 px WebP quality 94 без апскейла. Старые media не меняются. Визуальная приёмка и CI ожидаются.

## 09.12.2026 — дополнительные линии, одна скамейка, вход

PR #1327 / [660](../660/description.md): дополнительные цвета наследуются от line_color, inner_marking — прямоугольник или волейбольный шаблон, free_throw_inner — solid/dashed, одиночная скамейка у выбранного торца, entrance — проём с размером и позицией в стене/ограждении. JSON расширен аддитивно; старые значения и права сохранены. Общий renderer для preview/public. CI и визуальная приёмка ожидаются.


## 28.12.2026 — индивидуальные параметры прилегающих зон

Используются штатные label/select/number/checkbox и условная видимость контролов в существующей сетке Venue Creator, без новых глобальных стилей. Настройки сохраняются в visual_settings отдельно для каждого проёма; общий вид скрывает новые объёмы по умолчанию. [Контракт](../../../specification/court-adjacent-areas.md). Пакет к сверке на актуальном MAIN VDS, не полный релиз DEV.
