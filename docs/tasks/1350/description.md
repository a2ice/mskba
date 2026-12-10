# 1350 — Аудит и оптимизация автоматизированных тестов и CI

[GitHub Issue #1350](https://github.com/a2ice/mskba/issues/1350)

## Запрос и ограничения

Владелец просит разобрать каждый тест проекта, определить нужность, убрать или исправить избыточные проверки верстки, заголовков, попапов и других косметических деталей, из-за которых блокируется CI. Сохранить проверки бизнес-логики и реальных пользовательских рисков. Работу по #1348 вести отдельно.

Изолированная ветка chore/1350-test-audit от dev. Базовый SHA: 0b36333c90219f5b1474d583f4efef79467ee335. Merge, deploy и изменения правил branch protection не входят в этот этап. Поскольку запрос на текущем этапе сформулирован как разбор, решения в реестре являются предложениями: тесты пока не удалены и не отключены.

## Правила принятия решений

Применять существующий [CaseRule10](../../specification/agent-rules.md#caserule10---добавлять-тесты-соразмерно-риску). Для каждого конкретного метода/сценария проверять его фактические assertions, исходный защищаемый контракт и пересечение с другими тестами, а не только имя файла.

- KEEP — уникальная полезная проверка существенного риска, достаточный уровень.
- REWRITE — полезный сценарий с хрупкой реализацией: проверять результат, данные, запросы, доступ или семантику вместо конкретного текста/CSS/DOM/исходника; по возможности выбрать более дешёвый уровень.
- MERGE — дублирующий/пересекающийся тест; до удаления убедиться, что целевой тест защищает все необходимые ветки.
- REMOVE — только косметический/необоснованный тест либо доказанное дублирование без уникальной проверки.
- MOVE_TO_UI_REVIEW — косметическая проверка, переносимая в визуальный чеклист/UI Studio, а не в блокирующий PHPUnit/Node.
- PENDING — ещё не разобрано; не считать решение принятым.

Нельзя автоматически удалять все assertSee, DOM/XPath, UI или интеграционные тесты. Например, отсутствие чужого аватара, приватного комментария, кнопки опасного действия, доступного имени, корректный action, CSRF, отмена без запроса и отсутствие двойного бронирования являются функциональными или security-контрактами. Проверку приватности нельзя заменять одним HTTP 200; скрытие кнопки не заменяет проверку полномочий на сервере.

## Реестр и baseline

- [inventory.tsv](inventory.tsv) — запись на каждый статически обнаруженный тестовый метод/Node-сценарий/Python-метод и на каждый отдельный integration script. Имена и номера строк относятся к базовому SHA. Поля decision/rationale заполняются только после предметного просмотра. Сигналы и приоритет — эвристика для навигации, не классификация по нужности.
- [phpunit-data-sets.tsv](phpunit-data-sets.tsv) — отдельная сверка и поштучное решение по 30 исполнениям data providers в 4 методах PHPUnit (это не дополнительные 30 методов в основном inventory).
- [files.tsv](files.tsv) — файловый реестр всех наборов, скриптов и 44 workflow.
- [ci-node-coverage.tsv](ci-node-coverage.tsv) — статическая достижимость JS-файлов из ci.yml, включая прямые imports других test-файлов.

Статически обнаружены: 537 файлов PHPUnit, 3148 методов; 98 JS-файлов, 487 объявлений; 2 Python-файла, 13 методов; 5 отдельных PostgreSQL integration scripts. Всего 3653 записи. Это **не** количество исполнений PHPUnit/Node: data providers, циклы, динамические вызовы, helper-ы и standalone сценарии нужно сверить с runtime discovery. В основную PHP-сборку входят Unit/Feature. PostgreSQL-скрипты исполняются отдельным workflow с disposable PostgreSQL; SQLite не заменяет эти проверки.

После седьмого пакета: 505 записей (KEEP 200, REWRITE 267, MERGE 15, REMOVE 1, MOVE_TO_UI_REVIEW 22). Остальные 3148 PENDING, из них 438 имеют предварительные сигналы для ранней проверки исходников/разметки. Не применять предложенные решения массовой заменой.

## Подтверждённые проблемы CI

- [Run 48519698825](https://github.com/a2ice/mskba/actions/runs/48519698825), 10.12.2026: 3169 passed, 3 failed, 2 risky, 2 skipped, 28367 assertions. Падения MskbaAppAccountLayoutTest (два блока вместо другой компоновки; точный intro про аватар и никнейм) и MskbaAppAccountNavigationTest (точный intro в смешанном тесте навигации). Сохранить маршруты/active state; исключить фиксацию старой разметки и текста.
- [Run 48515012001](https://github.com/a2ice/mskba/actions/runs/48515012001) и [48401561158](https://github.com/a2ice/mskba/actions/runs/48401561158): упал не тест, а gate документационного следа UI. Отдельно оценить, должны ли допустимые пути docs/tasks/.../description.md учитываться наравне с docs/mskba_app/tasks/.../description.md, с сохранением обязательного следа. Не отключать gate молча.
- ci.yml сначала запускает FirstSystemUpdateProductionSmokeTest и ProjectUpdatesTest отдельным шагом, затем весь PHPUnit с теми же файлами. Повтор доказан конфигурацией. Оценить пользу раннего fail-fast и устранить повтор без потери покрытия.
- ci.yml использует вручную поддерживаемые списки Node-тестов: 67 файлов из 98 указаны непосредственно, ещё 4 достигаются статическими imports. 27 не достигаются статически из основного CI. Это не доказательство отсутствия запуска в других workflow; проверить их поштучно. Среди них — account-contacts-delete-dialog, account-contacts-ajax-verification, venue-create-validation, profile-inline-save. Потенциально важные проверки нельзя просто удалить; после ревью определить правильный gate.
- 44 workflow включают разовые диагностики и операции миграции данных; количество workflow не равно количеству обязательных тестовых jobs. Не запускать технические операции и деплои для аудита.

## Полный локальный baseline Node

10.12.2026: все 98 JS-файлов запущены напрямую в изолированном worktree с Node 22.23.3 (CI использует Node 22) и зависимостями существующего checkout с идентичным package-lock.json. Временная символьная ссылка на node_modules удалена после запуска. Команда:

    node --test --test-concurrency=2 tests/JavaScript/*.test.mjs tests/js/*.test.mjs

Результат: 526 исполнений, 520 pass, 6 fail, 0 skipped/cancelled, около 4.65 с на MacBook. На Node 24 с теми же зависимостями — те же 6 fail; первоначальное седьмое падение notification-popover было из-за отсутствующих зависимостей изолированного checkout, не из-за продукта. Число исполнений включает повторные импортируемые тесты и не равно числу уникальных статических объявлений.

Все 6 ошибок находятся в трёх файлах, не достижимых статически из основного ci.yml:
- account-contacts-ajax-verification.test.mjs — 4 ошибки до выполнения сценария, mock button не реализует querySelector и старый DOM-контракт. Исправить фикстуру, сохранить POST/CSRF, 429, SMTP failure и восстановление после ошибки refresh. Отдельно проверить безопасность null guard в продуктовой функции (не утверждать наличие регрессии без реального DOM).
- account-mobile-sticky.test.mjs — mock возвращает 44px для новой переменной --app-sticky-offset вместо корректного live offset/отсутствия значения. Переписать поведенческий тест смещения и переходов; отдельный тест точной CSS-разметки перенести в визуальную приёмку.
- profile-inline-save.test.mjs — падение на литерале «Сохранить остальные» вместо «Применить остальные». Сохранить проверку невозможности повторной записи охлаждаемого поля и bulk payload; убрать зависимость от копирайта.
- notification-popover.test.mjs — с зависимостями проходит; URL/приватность/семантика уведомлений должны остаться в покрытии. Не считать первоначальную ошибку модуля дефектом.

PHP suite на базовом SHA ещё не запускался в отдельном worktree; выше приведён фактический результат CI соседнего PR, а не новый локальный baseline PHP. PHPUnit runtime discovery сверена; Node/Python и поштучное ревью остальных записей остаются обязательными.

## Второй пакет предметного аудита и PHP runtime discovery

- Разобраны все методы следующих классов/файлов: MskbaAppContextBarCompactTest, MskbaAppHeaderAvatarTest, MskbaAppAccountProfileTest, AccountContactsDialogTest, MskbaAppModalOnboardingTest, modal-dragging, help-launcher-position, help-launcher-intro, venue-cover-parallax. Также 4 метода с data providers и все 30 их конкретных наборов.
- За этот пакет 104 новых записи основного реестра: 25 KEEP, 64 REWRITE, 10 MERGE, 5 MOVE_TO_UI_REVIEW. Решения по данным providers детализированы отдельно (28 KEEP, 2 REWRITE; без удаления кейсов). Суммарно 161/3653, остаток 3492. Число проверенных assertions внутри методов не равно числу методов.
- Найдены прямые пересечения между проверками CTA подтверждения в AccountProfile и ContextBarCompact: оставить общий статусный/маршрутный контракт, не дублировать 2 точки, порядок SVG и CSS.
- В MskbaAppAccountProfileTest тест с передачей system_role=superadmin не проверяет итоговую системную роль. При переработке усилить явным assert; не удалять auth/validation/audit.
- В modal-dragging тест pointercancel/Escape обещает проверку button cannot start dragging, но в теле нет такого pointerdown. Добавить реальный отрицательный сценарий. Сохранить Safari viewport regression и legacy lifecycle; 2 исходниковых теста focus и глобальный regex запрет heading tabindex заменить проверкой поведения/доступности, не запретом любого статического фокуса вне контекста.
- AccountContactsDialog: 24 метода разобраны. Не удалять 429, таймеры, срок кода, первичность контакта, отмену старого кода, отсутствие phantom code/утечки SMTP и запрет чужой записи. Точный текст ошибок, подписи и визуальное положение — не контракт.
- ModalOnboarding: 9 методов разобраны. Запрет записи, consent, logout и завершение setup оставить. Дублированные проверки preview/fragment объединять только после переноса уникальных веток.
- PHPUnit 12.5.27 на изолированном checkout: скопированы локальные vendor зависимости с совпадающим composer.lock (APFS copy), composer dump-autoload --no-scripts, php -d memory_limit=512M vendor/bin/phpunit --list-tests-xml. Обнаружено ровно 3174 исполнения из 537 классов и 3148 уникальных методов. Множество пар path+method совпало с inventory без пропусков и ложных записей. 26 дополнительных исполнений обусловлены 4 data providers (30 наборов суммарно). Все они разобраны в отдельном реестре. Это discovery, а не прогон полного PHP suite.
- Решения пока не применялись: в этом пакете только audit docs, без изменений тестов/CI и без merge/deploy.

## Третий пакет: мероприятия, расписание, аренда и приглашения

- На том же базовом SHA разобраны целиком EventCatalogPresentationTest, EventNativePageTest, VenueHeaderOccupiedSlotRegressionTest, VenueAppScheduleActivitiesTest, event-draft-panels.test.mjs и venue-rental-search.test.mjs; дополнительно один API horizon-сценарий VenueRentalPreRequestTest и 13 методов EventParticipationInvitationTest. Всего +80 записей (29 KEEP, 49 REWRITE, 2 MOVE_TO_UI_REVIEW), суммарно 241/3653, осталось 3412. Решения по остальным методам этих двух больших классов и другим файлам не принимались.
- В EventNativePageTest сохраняются расчёт денежных сумм в minor units, независимость цены участия от аренды, personal templates, права организатора, idempotent delete/restore, сохранение активной брони и слота, закрытие/повторное открытие события и read-only report. Убрать копирайт, старые data markers и точную HTML-компоновку, сохраняя проверку функциональных действий.
- В VenueHeaderOccupiedSlotRegressionTest и VenueAppScheduleActivitiesTest нужно сохранить private/draft title/URL isolation, occupancy states, hall scope, работу исключений, текущее/временное закрытие и неизвестные часы, правильную версию счётчиков, eligibility cashback. Ровно девять видимых DOM-дней — не финансовый контракт; **девятидневный лимит пакетного API** и максимальный horizon остаются в VenueRentalPreRequestTest. Это разные проверки.
- Новые кандидаты визуальной приёмки: точные padding 5px, min-height 51px, font-size 90%/9.9px у календарных карточек; положение FAQ launcher относительно draft footer. Положение и внешний вид проверять в браузере, не через CSS/JS regex.
- Риски недостаточного покрытия: event catalog map test проверяет отсутствие private title во всём HTML, но не конкретный payload карты; добавить прямую проверку набора точек без private ID/URL. В EventNativePageTest проверка скрытия item prices выполняется организатором; добавить guest/outsider и serialization. Payment privacy test имеет fixture invoice number, но не проверяет его отсутствие у outsider: проверить invoice-specific data/links, не ослабляя статусные проверки. В VenueAppScheduleActivitiesTest private event fixture не имеет участников, поэтому отрицательная проверка счётчиков может проходить тривиально: добавить private participants. В schedule test есть closed exception fixture, но нет явной проверки закрытой даты. Это недостатки тестов, не подтверждённые дефекты продукта.
- JS event draft: оставить actual validation, dirty/invalidation, async errors, date-only payload, timezone and rollover; placeholder deliberately uses local device time plus one hour and never fills submitted value. JS rental: оставить actual eligibility/run grouping, unknown vs requestable, stale checks, midnight, per-hall horizon, price-only, ranked selection. Точные summary-фразы заменить semantic result, source regex вокруг CTA/quote/preview — поведенческим тестом без реального создания брони.
- Приглашения: сохранить token scope, no-referrer, GET без выдачи, dedup, revoke, чужой доступ, private report/media, consent, ended/closed boundaries, отсутствие auto-claim. Точный текст кнопок, заголовки, формат адреса и sticky разметка не должны блокировать CI. Предварительная/фиксированная/бесплатная стоимость и отсутствие автоматической оплаты — важное смысловое различие, не удалять вместе с текстом tooltip.
- Аудит проведён по исходникам, тесты и CI не менялись и новый прогон не выполнялся. Перед применением сверить изменившиеся со времени baseline тесты с актуальной dev, особенно параллельно развиваемые event/rental/invitation. Продолжить с оставшимися методами Invitation/EventWorkflow/VenueRentalPreRequest и venue-day-booking; не применять изменения до завершения/согласования соответствующего пакета.

## Четвёртый пакет: завершение приглашений и интерактивный календарь

- Все оставшиеся 29 методов EventParticipationInvitationTest и все статические объявления venue-day-booking.test.mjs разобраны; по обоим файлам больше нет PENDING. За пакет +76 записей (KEEP 31, REWRITE 41, MERGE 1, MOVE_TO_UI_REVIEW 3); суммарно 317/3653, осталось 3336. Учитывать отдельные runtime cases и imports, а не считать каждый Node execution уникальным объявлением.
- Сохранить invitation expiry/closure, after-end attendance без автоматической оплаты, dedup shared links/visits, trust только после явного принятия, native game admission vs event participation, scope Reverb, encryption/no-referrer и after-commit/rollback. Убрать literal captions, exception strings и notification title selection (при наличии стабильного discriminator).
- В тесте двух выбранных слотов цикл по guest/auth использует mountDayBooking() без параметра viewerAuthenticated (default true); оба исполнения проверяют одинаковое состояние. Исправить fixture и проверить реальный guest/auth submit boundary. В тесте стрелок имя говорит о девяти сутках, но fixture содержит три доступных дня: сохранить реальную проверку границ и переименовать.
- Другие недостатки: price-only test обещает unpriced selection, но проверяет лишь submit без выбранных слотов; Schedule Studio stale-or-changed проверяет лишь stale; chat menu only editing вручную меняет hidden без edit lifecycle; private popup fixture уже null, не проверяет утечку ранее открытых данных; paid invitation test не проверяет отсутствие event_participation_invoices при обычном accept. Добавить соответствующие отрицательные/переходные cases. Это пробелы тестов, не подтвержденные дефекты продукта.
- Nearby privacy сейчас проверяется regexp только участка fetchVenues; он не доказывает отсутствие передачи координат во всех запросах. Заменить реальным opt-in/revoke/denial harness с перехватом исходящих запросов приложения; отдельно оценить сетевое поведение внешней карты.
- CSS-only проверки 86dvh/860px/91dvh, colon/row alignment/gap 6px, footer flex/min-width 130px — визуальная приёмка с реальным mobile/Safari viewport, не source regexp. Сохранить close/focus, no hidden action, доступность controls. Source regex для booking-only activities объединить с уже разобранным PHP контрактом только после переноса mixed-day fixture.
- В остальных mixed JS tests сохранять exact money/slot/date/court payload, quote failure, stale/unknown vs available, price-only vs inquiry, auth/owner permissions, no fabricated events, navigation, no duplicate requests и безопасность. Реальные поведенческие тесты вместо привязки к формулировкам/CSS/именам функций.
- Изменения только в audit docs. Следующий пакет: EventWorkflowTest, оставшиеся VenueRentalPreRequestTest и другие lifecycle/finance сценарии. Перед применением всех решений сверить актуальную dev.

## Пятый пакет: EventWorkflow и VenueRentalPreRequest

- Полностью завершён предметный разбор EventWorkflowTest (36 методов) и VenueRentalPreRequestTest (28 методов, один уже разобран в пакете 3). Новые решения: 63 записей (KEEP 24, REWRITE 38, MERGE 1); всего 380/3653. Не удалять бизнес-тесты из-за наличия косметических assertions.
- В EventWorkflow сохраняются resource scope, working hours/exception, overlap vs adjacency, booking cancellation vs soft-delete, capacity, role/permission, exact time boundaries, atomic transfer, participant statuses, photo storage/tag security, past filters и responsibility. Убрать точные flash errors/status, CSS/emoji, popup headers и formatting из тяжелых Feature tests; проверять реальные данные и разрешенные действия.
- Найдены слабые сценарии: перенос между площадками проверяет managed source→free, но не free→managed target; изменение duration проверяет лишь event, не связанную booking; join/leave capacity тест только flash, без DB state; outsider edit проверяется по сообщению, затем данные перезаписываются owner (нужен snapshot до owner edit); date filters не имеют fixture за диапазоном; private candidate add не проверяет DB missing; отказ будущего completion проверяет status, но не отсутствие result/completed_at. Это пробелы тестов, не подтвержденные дефекты.
- Два запрета изменения состава (ended by time vs COMPLETED status) предложено объединить в параметризованный контракт, сохранив обе независимые причины, negative GET/POST и DB unchanged. Проверить PATCH/DELETE существующего участника по действующей бизнес-политике; не переносить ограничения на отдельный сценарий actual attendance через приглашение без проверки.
- В VenueRentalPreRequest сохраняются nonoccupying request, idempotency, half scope/price, timezone, closure/horizon, no booking/payment before consent, immutable quote, grant/revision/revocation, inbox/private attachments, proposal expiry and recheck, thread continuity и real guest registration/auth. Тексты notification title и CTA не должны определять тип уведомления или право; заменить стабильным discriminator после проверки доступности.
- Тест revoked representative проверяет blocked account, а не отозванный grant; добавить ветку или сверить покрытие отдельного grant lifecycle. Тест competing acceptance последовательный, не доказывает настоящий конкурентный mutex. Проверку реального параллелизма оставить PostgreSQL integration suite, если такой сценарий там есть, иначе обозначить пробел.
- В rental information review price change сейчас определяется только фразой Стоимость изменилась: добавить проверку текущей суммы в review data и неизменного snapshot. Other-court alternative проверяет разрешения для published target, но не отказ hidden target. Эти проверки усиливать при реализации, не считать ошибки продукта доказанными.
- Аудит по исходному baseline, без изменения тестов/CI и без нового прогона. Перед применением сверить текущую dev. Следующий пакет — прочие VenueBooking lifecycle/payment/quote и EventFirstFunnel, затем оставшиеся приоритетные UI/source checks.

## Шестой пакет: EventFirstFunnel, PaymentProviderPort, VenueBookingPolicyQuote

- Полностью разобраны три класса: EventFirstFunnelTest, PaymentProviderPortTest, VenueBookingPolicyQuoteTest. Новые решения: 60 (KEEP 39, REWRITE 21); всего 440/3653. Все шесть методов PaymentProviderPort сохранить.
- EventFirstFunnel: сохранить private draft and invitation scope, versioned reconfirmation, GET/check nonmutation, atomic publication, no automatic booking, separate/alternative slots, independent child games, sport configuration, per-game roster/invitation/reverb/lifecycle, participant capacity, roles и migration compatibility. Убрать CSS/heading/CTA assertions, заменить title-based notification lookup по доступному discriminator. Большой game invitation scenario содержит реальные security/lifecycle ветки; делить только с сохранением всех branches и сквозной проверки.
- Пробелы: Telegram test проверяет counts публикаций, не exact выбранные chat IDs; planning team search не содержит явных private/temporary fixtures (сначала уточнить actual domain flags); guest wizard test проверяет только unauthorized POST; organizer attendance default test явно передает true. Reconfirmation проверяет dedup audit event, не количество самих уведомлений. Эти замечания относятся к тестам на baseline, не доказанные дефекты продукта.
- Payment provider: сохраняются invalid signature, amount/currency/merchant/reference, duplicate/out-of-order webhook, safe payload без card/secret, retry reconciliation, late money without reviving expired booking. Sequential retry не доказывает реальный параллелизм; отдельная PostgreSQL проверка нужна при отсутствии покрытия.
- Quote: сохраняются exact minor units, price breakdown, price floor, step/timezone/horizon, immutable policy/quote versions, scope permission, client amount tampering, rate limit, disabled feature. Catch any policy exception плюс assertTrue(true) требует усиления конкретной причины и отсутствия записей. Filament toggle test на самом деле handler-only; working editors test только GET и headings — не доказывает save. Feature-off fixture без active policy может скрывать часть причины отказа; добавить published policy. Intruder price POST использует тот же payload, что owner; проверить changed amount и unchanged DB.
- PostgreSQL-specific migration test не удалять из-за skip на SQLite; отдельно сверить запуск в PostgreSQL CI. Никаких изменений product/test code и CI в этом пакете, нового прогона нет. Следующий пакет — VenueBookingLifecycleTest, pricing/tariff grid, special terms, expiry/billing и остальные UI/source candidates.

## Седьмой пакет: жизненный цикл аренды, истечение, специальные условия

- Полностью разобраны VenueBookingLifecycleTest (38), VenueBookingExpirySchedulerTest (5), VenueSpecialTermsTest (22). Новые решения: 65 (KEEP 44, REWRITE 21); всего 505/3653. Тарифная сетка VenueTariffGridTest остаётся на следующий пакет.
- Сохранить isolation of rental conversation edges, Reverb personal channels, revocation, individual read markers, nonoccupying requested state, terminal/paid state guards, optimistic version, idempotency, exact scope and occupancy, outbox retry and consumer dedup, migration, cancellation and authorization. Notification title/action_text заменить имеющимся payload.source, booking identity/action URL and recipient. Negative title-based checks могут пропустить нежелательную рассылку при изменении копирайта.
- View-only delegate test проверяет actual accept denial, но не reject или доступ к диалогу; separate grants test вызывает только reject, не actual approve/cross-right denial. Consumer rollback test бросает exception до какого-либо DB effect; добавить write-before-throw, rollback and retry. Terminal history helper проверяет только count; expired invalid transition отсутствует. Superadmin theme fixture является также владельцем; не считать доказательством независимого global admin права.
- Expiry dispatcher test с feature flag off использует future deadline, поэтому может проходить при игнорировании флага. Добавить due HELD и проверку on/off. Batch test проверяет лишь наличие хотя бы одного из двух ID при count=2; сравнить весь набор queued IDs с фактическим ordering contract.
- Special terms: сохранить integer rounding, commissions order, exact amounts, context validation, no stacking, limits, immutable quotes, idempotency, cross-user/court/venue protection, grant expiry and no-store/privacy. Public code test не включает guest/unconfirmed; pause test не сравнивает snapshot; expired offer name ошибочно говорит before quote вместо before redemption. Sequential last-use tests не подтверждают настоящий parallel lock. Blanket assertTrue(true) заменить конкретным reason/no writes, если причина доступна. Preview-only HTML assertions заменить actual functional action/no mutation, сохранить numeric price and XSS sentinel. Не считать перечисленные пробелы дефектами продукта без проверки.
- Только аудит по исходному baseline: тесты, CI и продуктовый код не изменены, новый прогон не выполнялся. Дальше VenueTariffGridTest, VenuePricingRulesTest, VenueCommissionPricingTest, billing/extension, затем приоритетные source/DOM checks.

## Порядок продолжения

1. PHPUnit runtime список и data providers сверены; сверить Node и Python; отдельные integration scripts разбить на контрактные сценарии, проверить остальные инструменты и проверки CI.
2. Разобрать недавние падения и приоритетные тесты исходников/верстки. Семь пакетов уже внесены в inventory. Проверять каждый pending, включая смешанные тесты: assertions безопасности, бизнес-логики и визуальные assertions часто находятся в одном методе.
3. Разобрать все модули Unit/Feature, Node, Python, PostgreSQL и cross-workflow. Проверить дублирование по защищаемому поведению, а не одинаковым названиям. Записать доказательство, в каком тесте сохраняется необходимая ветка.
4. После согласования изменений применять небольшими независимыми пакетами. Не понижать проверку до бессодержательной. Проверить функциональные UI-контракты (действия, ошибки, клавиатура, доступность) и визуальные сценарии в соответствующих контурах.
5. Сравнить baseline и итог: число тестов/проверок/время CI, реальные типы обнаруживаемых дефектов; запустить профильные тесты каждого пакета и полный CI перед передачей управляющему чату. Не считать уменьшение числа тестов самоцелью. Изменения CaseRule10 или CI-политики согласовать отдельно.

## Первый пакет визуальной приёмки

В UI Studio/ручном чеклисте сохранить: onboarding без лишней навигации, ширина и порядок блоков кабинета, login/register и юридическая страница на mobile/desktop, общие карточки коллекций и адаптивные таблицы, вид tooltip plain/help/visual. При этом обязательный onboarding, юридический документ и версия, права, маршруты, восстановление избранного, отсутствие двойных запросов и доступность не должны потерять автоматическое покрытие.

## Статус

Проведена начальная инвентаризация и предметный разбор 505 записей. Это не полный аудит. Реестр является рабочим источником для следующих пакетов; ни один тест пока не переписан, не удалён, не исключён из CI. Состояние #1348 и рабочие ветки других исполнителей не менялись.
