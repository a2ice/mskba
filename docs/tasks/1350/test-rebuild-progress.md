# #1350 — Пересборка тестов: журнал реализации

Ветка от dev fc2aa1e8fdbc18d34d003926a51fdf5c782afb5d. Целевой план и предыдущий аудит: chore/1350-test-audit, docs/tasks/1350/business-test-plan.md. Все изменения кандидатные до runtime/CI; продуктовый код не изменяется.

## D1 — отделение визуальной приёмки от автоматических бизнес-тестов

Убрано 24 объявленных тестов из 11 файлов. Список:

| Файл | До | После |
| --- | ---: | ---: |
| tests/Feature/Backoffice/ResponsiveTablesAuditTest.php | 4 | 0 |
| tests/Feature/Backoffice/ContractTablePresentationTest.php | 2 | 0 |
| tests/Feature/Ui/TooltipPresentationContractTest.php | 2 | 0 |
| tests/Unit/PageBuilderBackgroundUtilitiesTest.php | 1 | 0 |
| tests/Feature/Identity/MskbaAppPlayerLogoDialogContractTest.php | 2 | 0 |
| tests/Feature/MskbaAppAccountLayoutTest.php | 7 | 2 |
| tests/Feature/MskbaAppContextBarCompactTest.php | 10 | 7 |
| tests/Feature/Identity/MskbaAppPlayerAvatarGalleryContractTest.php | 5 | 3 |
| tests/Feature/Identity/MskbaAppPlayerEquipmentDialogContractTest.php | 3 | 2 |
| tests/Feature/Identity/MskbaAppPlayerUniformInlineEditContractTest.php | 2 | 1 |
| tests/Feature/Identity/MskbaAppPlayerAvatarSelectionContractTest.php | 2 | 1 |

Сохранены business/privacy проверки, фактические URL/доступность основных действий, реальные backend tests UniformStudioFeatureTest, UniformTeamFeatureTest, PlayerCharacterAiFlowTest и AccountAvatarTest. Удалённые проверки CSS/шаблонов не доказывали runtime. В частности logo source/options проверяются через реальные создание/редактирование формы, изоляцию и AI payload; UI-выбор формы и logo нужно принять в браузере.

### Чек-лист визуальной и функциональной приёмки (не пройден)

- Filament custom tables: desktop и mobile, скролл без обрезания, читаемые подписи ячеек/доступность действий, contract history; без проверки процентов CSS и класса.
- Tooltip: plain/help/visual, опциональный индикатор, hover/focus/touch, динамически добавленные элементы, доступные подписи. Legacy theme также проверить если поддерживается.
- Account: заголовок/сайдбар/intro, фото/баннер и адрес в доступных настройках, login/register и legal consent page. Сохранены onboarding и переход к настройкам никнейма. Правильность доступа и согласия защищена отдельными бизнес-тестами.
- Context bar: подтверждение доступно unconfirmed, отсутствует у guest/confirmed и на странице подтверждения; play/help/share/back и breadcrumbs остаются доступными, без проверки порядка и количества SVG. Sticky sidebar и reduced motion визуально.
- Player: шкала роста, draggable ruler, отображение primary, equipment apply/cancel и фокус, inline uniform editor и выбор source/owned/team logo; проверить сохранение формы и фактическую генерацию, не фиксировать конкретные классы, размер checkbox или z-index. Source-only проверки с отдельным функциональным риском пока оставлены до замены.
- Page Builder: варианты фонов и отсутствие утечки стилей между секциями; безопасность CSS/HTML и публикация остаются отдельными тестами.

Не удалять на основании одного названия файла. В этом пакете просмотрены тела выбранных методов; источники проверок в других тестах сверены по конкретным файлам/методам. Отдельно нужна runtime-проверка и ревизия всех оставшихся client state contracts. CI/workflows не изменены.

## D2 — визуальные дубли в предметных Feature suites

Убрано 14 объявленных методов из 10 файлов. Сохранили runtime checks: реальные данные/пагинация/ACL каталога, offer pricing и reward changes, private initial avatar/face URLs, uniform API owner scope и legacy metadata/coordinates, role mutation/cooldown/onboarding, widget server cooldown и validation, wallet transfer request ACL/no money/cooldown. Сняты exact geometry/placeholder asset/markup order и повторные smoke представления.

| Файл | До | После |
| --- | ---: | ---: |
| tests/Feature/MskbaAppPlayerFirstPaintTest.php | 4 | 2 |
| tests/Feature/Content/UnifiedAppCategoryCatalogTest.php | 11 | 10 |
| tests/Feature/Content/MobileContextDockTest.php | 7 | 6 |
| tests/Feature/Venue/VenueShowPageTest.php | 14 | 13 |
| tests/Feature/Ai/PlayerAvatarGenerationOfferTest.php | 10 | 8 |
| tests/Feature/UniformStudioFeatureTest.php | 15 | 13 |
| tests/Feature/MskbaAppAccountRolesTest.php | 10 | 9 |
| tests/Feature/Dashboard/DashboardWidgetLayoutDelayTest.php | 6 | 4 |
| tests/Feature/Finance/AccountWalletTest.php | 3 | 2 |
| tests/Feature/Finance/WalletTransferRequestWorkflowTest.php | 4 | 3 |

В браузерной приёмке дополнительно: catalog mobile filters и result footer, venue anchors/порядок секций, avatar loading/first paint и gender placeholders, uniform drag/reset/metadata retention, role navigation после enable/disable, dashboard layout/countdown, wallet menu и реальные формы wallet/venue creator. Не считать статические source assertions доказательством этих клиентских процессов. Runtime/CI ещё не выполнялись.

## D3 — удаление декоративных JS assertions

Убрано 12 объявленных Node tests из 9 файлов без удаления файлов/изменения CI. Реальные тесты исполнения client handlers (validation, фильтры, контекст, drag/keyboard, запросы и ошибки, draft navigation, sticky state, midnight formatter) сохранены. Сняты exact CSS pixels/classes/заголовки, декоративное размещение и повторные проверки анимаций. В браузерной приёмке: мобильные фильтры и их доступность, offer в нужном разделе, формы создания, help reduced-motion/focus и вариант venue, modal drag indicator, cooldown tooltip, FAQ footer overlap, layout панели группы и sticky sidebar. Эти пункты не считаются автоматически проверенными.

| Файл | До | После |
| --- | ---: | ---: |
| tests/JavaScript/mobile-dock-context.test.mjs | 10 | 7 |
| tests/JavaScript/venue-time-label.test.mjs | 4 | 3 |
| tests/JavaScript/venue-create-validation.test.mjs | 7 | 6 |
| tests/JavaScript/help-launcher-intro.test.mjs | 6 | 4 |
| tests/JavaScript/modal-dragging.test.mjs | 12 | 11 |
| tests/JavaScript/profile-inline-save.test.mjs | 4 | 3 |
| tests/JavaScript/event-draft-panels.test.mjs | 13 | 12 |
| tests/JavaScript/venue-interest-group.test.mjs | 4 | 3 |
| tests/JavaScript/account-mobile-sticky.test.mjs | 2 | 1 |

Runtime/CI не запускались; main/dev не менялись.

## D4 — объединение однородных бизнес-сценариев Acquisition

AcquisitionCampaignEntryTest 7 → 5: три unavailable состояния проверяются одним контрактом no attribution; отдельный unknown 404 и actual landing/attribution сохранены. AcquisitionOnboardingTest 9 → 8: direct visit включён в сценарий resume после login, проверены channel, отсутствие пользователя, location state, отсутствие дублей и canonical linkage. Удалено 3 метода, независимые ветви не удалены; количество HTTP вызовов в первом объединении не уменьшается и не следует обещать равное сокращение runtime.

## D5 — крупная пересборка и постоянные правила

По согласованию пользователя прекращаем пометодный микроаудит: группируем проверки по реальным контрактам, сокращаем целыми блоками source-only/визуальных дублей. CaseRule10 дополнен обязательным preflight и критериями тестов для будущих архитектурных внедрений. Актуальная карта 237 контрактов перенесена в реализационную ветку, COM-06 скорректирован по существующим billing tests. Не считать непроверенные клиентские сценарии покрытыми; незаменённые высокорисковые контракты сохранять.

## D6 — пакетная ликвидация низкоценностного контура представления

Снято 73 объявленных тестов из 28 файлов, 20 файлов удалено. Это не число runtime data sets. Удалённые suites по декоративным анимациям/scroll geometry, UI source contracts, style and layout, demo test; реальные бизнес-тесты Identity, Auth, UniformTeam/Studio, PlayerCharacterAiFlow, PlayerCharacterGenerationUx, PlayerGenerationBillingState, acquisition, ACL, notifications и booking сохранены. Навигация: основной smoke и доступность role-dependent routes остаются. Confirmed profile authorization, canonical alias, FAQ draft protection и actual privacy decisions остаются. Убраны только избыточные явные пути удалённых JS файлов в CI (9); jobs/permissions/critical tests не отключены.

| Файл | До | После |
| --- | ---: | ---: |
| tests/Feature/Identity/MskbaAppPlayerAvatarGalleryContractTest.php | 3 | 0 |
| tests/Feature/Identity/MskbaAppPlayerPersonalEditorContractTest.php | 1 | 0 |
| tests/Feature/Identity/MskbaAppPlayerUniformSelectorContractTest.php | 5 | 0 |
| tests/Feature/Identity/MskbaAppPlayerUniformInlineEditContractTest.php | 1 | 0 |
| tests/Feature/Identity/MskbaAppPlayerAvatarSelectionContractTest.php | 1 | 0 |
| tests/Feature/Identity/MskbaAppPlayerEquipmentDialogContractTest.php | 2 | 0 |
| tests/Feature/MskbaUnifiedMenuRenderTest.php | 1 | 0 |
| tests/Unit/UserSystemRoleAvatarBadgeTest.php | 1 | 0 |
| tests/Unit/ExampleTest.php | 1 | 0 |
| tests/Unit/VenueCatalogDescriptionTest.php | 1 | 0 |
| tests/JavaScript/native-datetime-controls.test.mjs | 2 | 0 |
| tests/JavaScript/account-collection-design.test.mjs | 4 | 0 |
| tests/JavaScript/page-builder-hero-responsive.test.mjs | 5 | 0 |
| tests/JavaScript/page-builder-ball-scroll.test.mjs | 4 | 0 |
| tests/JavaScript/section-scrollspy.test.mjs | 3 | 0 |
| tests/JavaScript/help-launcher-position.test.mjs | 1 | 0 |
| tests/JavaScript/mobile-account-scroll-flip.test.mjs | 3 | 0 |
| tests/JavaScript/venue-creator-r5-scroll.test.mjs | 2 | 0 |
| tests/JavaScript/venue-creator-scroll.test.mjs | 5 | 0 |
| tests/JavaScript/venue-cover-parallax.test.mjs | 3 | 0 |
| tests/Feature/MskbaAppAccountNavigationTest.php | 18 | 11 |
| tests/Feature/MskbaAppAccountProfileTest.php | 28 | 20 |
| tests/Feature/MskbaAppHeaderAvatarTest.php | 8 | 4 |
| tests/Feature/MskbaAppGuidedPrivacyTest.php | 11 | 10 |
| tests/Feature/MskbaAppModalOnboardingTest.php | 9 | 8 |
| tests/Feature/Identity/MskbaAppPlayerGenerationPendingBalanceContractTest.php | 2 | 1 |
| tests/Feature/Ai/PlayerCharacterGenerationUxTest.php | 10 | 9 |
| tests/Feature/Shop/ShopCatalogControlsTest.php | 2 | 1 |

Приёмка в браузере: hero/parallax/ball/scroll, sticky navigation, date/time sizing, menu, collection filters/restore/pause, avatar gallery and selection, equipment cancel/apply, personal editor/moderation, uniform source and read-only/inline edit. Удалённые source-only проверки не доказывали runtime; клиентские риски paid generation/accidental submit и stale state отмечены отдельно — оставлены исходные проверки pending balance и app-player workspace до функциональной замены. Backend billing защищён существующими тестами. Риск клиенского выбора/preview отдельно проверить до интеграции. Не утверждаем успешную приёмку/CI.

## D7 — группы JS в крупных функциональных suites

Удалено 26 объявленных тестов из 9 файлов. Сохранили runtime: stale/unknown availability, exact court/date/scope, quote/booking distinction, private booking/event details, ACL, actual calendar selection, midnight payload, failure recovery, game draft and auth, toast acknowledgement/queue, modal pointercancel/keyboard/focus, avatar paid generation source checks and billing backend, metro multi-select. Убраны exact CSS, SVG, copy, modal geometry and redundant source-only UI wiring. Проверки theme-specific presentation не доказывают поведение; в browser acceptance отдельно подтвердить iOS calendar/modal footer, map touch/wheel/preview, favorite dialog, dropdown labels, mobile field sizing, avatar tabs/errors and accessibility, notification contact actions. No CI changes, no runtime claims.

| Файл | До | После |
| --- | ---: | ---: |
| tests/JavaScript/venue-day-booking.test.mjs | 46 | 36 |
| tests/JavaScript/venue-rental-search.test.mjs | 18 | 17 |
| tests/JavaScript/event-game-plan.test.mjs | 6 | 4 |
| tests/JavaScript/notification-toasts.test.mjs | 15 | 14 |
| tests/JavaScript/notification-topic-panels.test.mjs | 9 | 7 |
| tests/JavaScript/modal-dragging.test.mjs | 11 | 7 |
| tests/JavaScript/app-player-workspace.test.mjs | 6 | 2 |
| tests/JavaScript/venue-time-label.test.mjs | 3 | 2 |
| tests/JavaScript/venue-metro-picker.test.mjs | 4 | 3 |

## D8 — UI presentation in design, CMS, account

Removed 15 declared tests across 9 files. Kept theme asset publication, revision retention, ACL, font/license files, migration data preservation, hero validation and audience visibility, staging-only publisher guards, public routes, role mutation/cooldown and confirmation eligibility. Removed exact fonts/copy/arrow/geometry and duplicate legacy role presentation (actual full-update POST remains in AccountParticipationRolesTest). Browser acceptance: theme preview/editor, responsive hero layers and tablet/mobile positions, map container/zoom controls, account greeting, role switches and accessible breadcrumbs/context actions. Runtime not executed.

| File | Before | After |
| --- | ---: | ---: |
| tests/Feature/DesignThemeBackofficeTest.php | 6 | 5 |
| tests/Feature/DesignThemeCodeEditorTest.php | 9 | 7 |
| tests/Feature/HomepageTournamentsSceneTest.php | 4 | 3 |
| tests/Feature/VenuesMapContainerPlateTest.php | 3 | 2 |
| tests/Feature/VenuesMapZoomChevronTest.php | 2 | 1 |
| tests/Feature/UniversalHeroSliderTest.php | 13 | 10 |
| tests/Feature/MskbaAppAccountAddressingTest.php | 4 | 2 |
| tests/Feature/MskbaAppAccountRolesTest.php | 9 | 7 |
| tests/Feature/MskbaAppContextBarCompactTest.php | 7 | 5 |

## D9 — repeated rendering across identity, catalog and admin

Removed 18 declared tests across 9 files. Kept confirmation authorization/required fields/primary contact and role independence on actual POST, context-bar visibility, contact code resend/expiry/ownership/primary change, avatar lifecycle, actual catalog query and real entity data, team creation and invitation workflow, staff role access and actual mutation, admin search/presence/audit, manual court sync availability. Browser acceptance: primary contact and delete actions, current confirmation fields, keyboard and scoped feedback, catalog search/filter submission and pagination/infinite scroll, mobile sign-in and navigation, team create link and editor modal fields. No business suite disabled. Runtime not executed.

| File | Before | After |
| --- | ---: | ---: |
| tests/Feature/Identity/AccountConfirmationWizardTest.php | 14 | 10 |
| tests/Feature/Identity/AccountContactsDialogTest.php | 24 | 20 |
| tests/Feature/Identity/AccountAvatarTest.php | 8 | 7 |
| tests/Feature/Content/UnifiedAppCategoryCatalogTest.php | 10 | 8 |
| tests/Feature/Content/MobileContextDockTest.php | 6 | 3 |
| tests/Feature/MskbaAppTeamDiscoveryTest.php | 11 | 10 |
| tests/Feature/Backoffice/UserRoleDetailPageTest.php | 7 | 6 |
| tests/Feature/Backoffice/VenueCourtSyncConsoleTest.php | 2 | 1 |
| tests/Feature/Admin/AdminPagesTest.php | 7 | 6 |

## D10 — venue/event/invitation presentation and common lifecycle contracts

Removed 11 declared tests across 9 files. Event management lock now exercises both COMPLETED before scheduled end and elapsed time with PUBLISHED, preserving HTTP denial and no participant insert. Venue create navigation groups guest/unconfirmed/confirmed branches into one contract (not equivalent runtime reduction). Retained actual venue creation, permissions, event listing/map query, booking and invitation lifecycle. Browser acceptance: event map and count, event catalog layout/filter affordances, venue title/toolbar and editor breadcrumbs, invitation and subscription navigation. No runtime executed.

| File | Before | After |
| --- | ---: | ---: |
| tests/Feature/Venue/VenueShowPageTest.php | 13 | 12 |
| tests/Feature/Venue/VenueCatalogPresentationTest.php | 3 | 2 |
| tests/Feature/Event/EventWorkflowTest.php | 36 | 34 |
| tests/Feature/Event/EventCatalogPresentationTest.php | 2 | 1 |
| tests/Feature/Invitation/EventParticipationInvitationTest.php | 45 | 44 |
| tests/Feature/PlayInterest/PlayIntentApiTest.php | 36 | 35 |
| tests/Feature/Venue/PublicVenueCreateEntryTest.php | 28 | 26 |
| tests/Feature/Venue/VenuePublicContextManagementActionsTest.php | 3 | 2 |
| tests/Feature/Venue/AccountVenueEditorTest.php | 17 | 16 |

## D11 — grouped legacy/presentation checks and follow-up corrections

Removed 11 declared tests. Corrected D10 event lock fixture to retain completed ordinary game vs elapsed historical game_training; preserved authorized court index GET in the existing venue editor smoke. Explicit null expiry is now checked in the richer restore-in-place scenario, including foreign-owner denial and repeated restore. Retained actual player renderer mode and private media checks, team map visibility, Telegram auth/context and contact linking, venue duplicate merge/audit, widget persistence and validation, dev SEO noindex and analytics guard. Browser acceptance: avatar editor, team menu, Telegram home navigation, admin duplicate table, dashboard styling, favicon on dev/prod. No runtime executed.

| File | Before | After |
| --- | ---: | ---: |
| tests/Feature/Event/EventWorkflowTest.php | 34 | 34 |
| tests/Feature/Venue/AccountVenueEditorTest.php | 16 | 16 |
| tests/Feature/PlayInterest/PlayIntentApiTest.php | 35 | 34 |
| tests/Feature/Identity/AccountPlayerCharacterStageTest.php | 2 | 1 |
| tests/Feature/Team/TeamCatalogDefaultCategoryTest.php | 3 | 2 |
| tests/Feature/Telegram/TelegramMiniAppAuthTest.php | 21 | 18 |
| tests/Feature/Venue/VenueDuplicateWorkflowTest.php | 17 | 15 |
| tests/Feature/Dashboard/AccountDashboardTest.php | 15 | 13 |
| tests/Feature/Content/SeoAppThemeMigrationTest.php | 8 | 7 |

## D12 — shared UI JS, keep behavior rather than decoration

Removed 13 declared tests across 9 files: exact header/toolbar layout, photo placement, spinner markup, FAQ 5px gap, favorite icon placement, shortcut hint layout, chat composer decorative HTML, past event card style and help pill animation. Retained actual sticky safe-area behavior, count error/loading data, FAQ navigation, stale favorite result guard, actual shortcut once/IME/busy, safe chat origin and read logic, pending/failed event behavior and accessible focus/reduced motion. Browser acceptance includes deleted UI scenarios; no runtime executed.

| File | Before | After |
| --- | ---: | ---: |
| tests/JavaScript/app-header-scroll.test.mjs | 5 | 3 |
| tests/JavaScript/venue-description-lightbox.test.mjs | 4 | 2 |
| tests/JavaScript/catalog-count-value.test.mjs | 2 | 1 |
| tests/JavaScript/context-faq-navigation.test.mjs | 3 | 2 |
| tests/JavaScript/favorite-header-count.test.mjs | 4 | 3 |
| tests/JavaScript/message-submit-shortcut.test.mjs | 4 | 2 |
| tests/JavaScript/notification-popover.test.mjs | 5 | 4 |
| tests/JavaScript/venue-past-activities.test.mjs | 2 | 1 |
| tests/JavaScript/help-launcher-intro.test.mjs | 4 | 2 |

## D13 — retire whole duplicate client suites

Removed 9 declared tests and 4 complete files. Avatar source regex suite is superseded by real multipart/upload/activate/delete/error/no-navigation tests in avatar-manager-ajax and backend AccountAvatar tests; 10 MB limit remains server-tested. Favorite label/copy and source regex move to browser acceptance; actual add/auth/cancel/resume and cross-dialog/stale state remain in favorite-action-flow and venue-favorite-follow-dialogs (verify discovery of former separately). Sticky account geometry and dismissible flash banner are UI acceptance, not business gates. CI only removed references to 2 deleted files. Runtime not executed.

- tests/JavaScript/account-avatar-upload.test.mjs: 4 → 0
- tests/JavaScript/favorite-heart-action-label.test.mjs: 3 → 0
- tests/JavaScript/account-mobile-sticky.test.mjs: 1 → 0
- tests/JavaScript/flash-banner.test.mjs: 1 → 0

## D14 — contacts lifecycle rebuild

ContactRelationsTest 25 → 11. Reused one fixture for linked provider redirects, first/secondary contact, canonical alias visibility+switch+duplicate denial, foreign mutation/verification ACL, code delivery/cooldown/resend and attempts, deletion/re-add. Kept correct code, expiry and unsupported channel separately. Dropped ORM-only relation smoke; actual contact persistence is covered by HTTP. Removed 14 methods; actual runtime not executed. More stringent wrong-code loop and re-add fixture must be validated on CI.

## D15 — authentication and registration lifecycle

Removed 5 declared tests: player registration asserts role assignment and persisted sports profile together; invalid role/missing consent share rejection fixture; browser login verifies no API tokens and logout; contact email login tests denial before verification and normalized successful login after verification. Preserved distinct JSON registration redirect cases, legacy role alias, mobile token permissions, ownership and revocation. No runtime executed.

- tests/Feature/Auth/RegisterTest.php: 10 → 8
- tests/Feature/Auth/LoginTest.php: 5 → 4
- tests/Feature/Auth/ContactLoginTest.php: 5 → 4
- tests/Feature/Identity/MobileAuthApiTest.php: 15 → 14

## D16 — privacy onboarding, contact and account contracts

Removed 12 declared tests: public consent denial+success and completion redirect, private variants, JSON mutation guard+missing consent+completion, HTML contact creation/verification, mailer failure and expiry in existing scenarios. Duplicate app-profile nickname/contact/avatar mutation suites consolidated against AccountNickname/ContactRelations/AccountAvatar and AJAX tests; retained actual app settings nickname link. Removed request-card geometry. Both onboarding transports, legal/privacy gates, profile locks and actual persisted state remain. No runtime executed; browser acceptance for avatar controls and profile layout.

- tests/Feature/MskbaAppAccountProfileTest.php: 20 → 17
- tests/Feature/MskbaAppPrivacyOnboardingTest.php: 7 → 4
- tests/Feature/MskbaAppModalOnboardingTest.php: 8 → 6
- tests/Feature/Identity/AccountConfirmationWizardTest.php: 10 → 9
- tests/Feature/Identity/AccountConfirmationAndProfileRequestsTest.php: 10 → 9
- tests/Feature/Identity/AccountContactsDialogTest.php: 20 → 18

## D17 — event creation contracts

EventFirstFunnelTest 32 → 27. Four rejected payloads share organizer/venue and assert no partial event/game/booking/interest after each request. Explicit empty child choices and omitted default share fixture and assert each newly created event independently. Retained all invitation reconfirmation, independent game lifecycle, roster, result and QR flows. No runtime executed; verify combined request state and separate event request IDs in CI.

## D18 — play intent and Telegram lifecycle contracts

Removed 10 declared tests: subscription idempotency, paused edits and validation in existing workflows; Telegram webhook routing, disabled transport, inherited price eligibility, poll guard, pending-to-completed bot login. Preserved distinct failure/retry/unknown-send, auth signatures, existing account with no contact, stale state, private data and poll idempotency. Restored scheduled event variant in D17. No runtime executed.

- tests/Feature/PlayInterest/PlayIntentApiTest.php: 34 → 31
- tests/Feature/Telegram/TelegramEventIntegrationTest.php: 26 → 23
- tests/Feature/Telegram/TelegramWebLoginTest.php: 6 → 5
- tests/Feature/Telegram/TelegramEventPollPublisherTest.php: 6 → 4
- tests/Feature/Telegram/TelegramBotLoginTest.php: 7 → 6
- tests/Feature/Event/EventFirstFunnelTest.php: 27 → 27

## D19 — смена стратегии: исполняемый кандидат BusinessCore

Created `docs/tasks/1350/business-core.json`, `tests/business-core.php` and `docs/tasks/1350/business-core.md`. Selected 157 PHP files (253 explicit methods, 118 whole suites) and 27 JS files in 16 risk families. Historical estimated size 998+126; actual discovery/runtime not run. Candidate selection deliberately does not remove, hide or disable the remaining full tests. Group labels do not establish coverage of all 237 contracts; explicit gaps and release gate documented. No product/CI changes.

## D20 — narrower candidate

43 whole suites reduced to risk-selected method lists; added private-tag search, native poll lifecycle and current rental-policy editing; included wallet/anonymization blockers. Candidate v2: 160 PHP files, 777 estimated PHP declarations, 27 JS files, 120 estimated Node declarations; 485 explicit PHP selectors. Full suite and CI untouched. Runtime unverified.

## D21 — robust candidate runner

Single filter size ~43 KB. Local PHP 8.4 experiment with a synthetic 39 KB comparable regex reproduced PCRE 'regular expression is too large'. Split into disjoint ≤12 KB class filter batches; no silent skip, aggregate exit code, all batches run. Actual project runtime remains unverified. Full CI unchanged.

## D22 — статическая и локальная проверка механизма отбора

- По сравнению с историческим dev d01f8975 перечитаны все 33 изменённые PHP-файла, включённые в кандидат. Все явно выбранные методы в этих файлах существуют. Шесть изменённых JS suites пересчитаны по исходнику. Для остальных файлов использована историческая инвентаризация + overlay, не runtime discovery.
- Уточнённая статическая оценка: 777 PHP + 118 Node = 895 объявленных проверок. Data sets и пять PostgreSQL scripts не включены в этот счёт как runtime cases. Исторический 3767 — приблизительная база другого среза.
- Локально PHP 8.4.24: синтаксис runner корректен; на синтетической fixture из 160 классов проверены четыре пакета, 563 ожидаемых имени включая data set, 83 исключённых имени не совпали. При искусственном отказе первого пакета запустились остальные PHP пакеты и реальный синтетический Node test, итоговый код 7 сохранился. Это тест механизма отбора, не тест Laravel/MSKBA и не фактический --list-tests приложения.
- Полный контур CI не изменён этим этапом, штатные проверки и PostgreSQL не отключены. Нужен запуск на checkout проекта с зависимостями и risk-gap reconciliation до перехода на новый gate. Не считать 895 окончательным достаточным набором и не удалять непроверенное покрытие автоматически.

## D23 — mandatory gap repair and actual isolated candidate validation

Added 37 explicit risk checks after reading current tests: mobile token registration/confirmation/settings boundaries, directed-trust rollback/tombstones, allow-list validation, staging bot isolation and circuit breaker, staff permission revision/rollback, tariff/occupancy and direct rental mode boundaries. Candidate v3 static estimate 814 PHP + 118 Node = 932; not a new release gate or runtime measurement. Important ID-31 legacy consent import and real PostgreSQL concurrency remain open, not claimed covered. Existing full CI and its PG workflow are unchanged. Added branch-only `.github/workflows/business-core-candidate.yml` to install dependencies, build frontend, discover actual full and candidate PHP cases and execute candidate PHP/JS on a GitHub runner. No deployment, environments or secrets; remove this temporary workflow before integration. Actual workflow status/results must be fetched and verified separately. This package deliberately repairs important coverage before further reduction.


## D24 — isolated GitHub-only refinement, 2026-12-14

Baseline confirmed by successful candidate runs 48954939117 and 48955233740: 815 PHP + 117 JS; full PHP discovery 3091 cases on the audit snapshot (not current dev). Audit branch was 75 commits behind dev and 28 ahead at start. Owner explicitly forbids merging into dev/main, deployment or touching DEV server with uncommitted virtual basketball court changes. All changes remain on chore/1350-business-test-rebuild; current dev reconciliation is a separate prerequisite before integration.

Physically removed 9 JS test declarations from five selected suites: schedule-studio-price-change 4→2 (CSS stacking and tooltip markup moved to browser acceptance; exact per-slot prices and geometry kept); contact-resend-cooldown 3→2 (source regex and exact copy removed; timer expiry and independent contacts kept, server cooldown behavior remains in account-contacts AJAX); favorite-header-count 3→2 (source wiring/markup and compact counter formatting removed; stale results and valid data retained); notification-toasts 14→12 (duplicate close/read paths removed; concurrent acknowledgement, safe URL/CSS, failure, unread retention and cross-tab synchronization kept); cookie-consent 6→3 (equivalent consent choices and failure branches grouped; exact toast copy removed, persistence and analytics safety kept).

Physically deleted two PHP files outside the candidate: MskbaAppAccountLayoutTest (2 cases, CSS geometry and intro link placement/new tab; privacy onboarding and account settings remain HTTP tested) and AdaptiveMenuGroupTest (4 cases, visual menu grouping and active indicators; authorization must be protected at actual endpoints). Browser acceptance for layout/menu and realtime wiring is not performed here. ContactConfirmationCopyTest was NOT removed: its notification destination differs by confirmation state and deserves a semantic replacement before removal.

Expected candidate size 815 PHP + 108 JS = 923; expected full PHP discovery 3085 on this snapshot. These are counts from source edits, not a confirmed new runtime result. No production code, existing release CI, PostgreSQL jobs or deployment configuration changed. Remaining: confirm isolated CI, risk-gap reconciliation including legacy consent import and PostgreSQL concurrency, further actual deletion, reconcile against new dev changes before any separately authorized integration. Do not equate candidate selection with physical reduction.
