# MSKBA — передача эпика Telegram #1320 управляющему чату

Дата передачи: 09.12.2026. Статус: разработка в этом чате завершена; дальнейшие действия только в основном управляющем чате. Это снимок состояния, а не утверждение о готовности production.

## 1. Цель и границы первого релиза

Организатор выбирает «Карточка мероприятия» (старый режим по умолчанию) или «Карточка + опрос Telegram». Бот отправляет карточку с Mini App и отдельный неанонимный нативный опрос в ответ на карточку: «Пойду / Не пойду / Подумаю», один вариант, разрешены изменение и отзыв. Карточка показывает фактический состав MSKBA («Участие (все источники)»), а не сумму голосов Telegram. Одна каноническая личность учитывается один раз. Старые inline-кнопки не возвращаем. Основной критерий MVP: создать тренировку на DEV, выбрать режим, опубликовать в закрытой группе, проголосовать, увидеть изменение участия на портале, переголосовать/отозвать, закрыть опрос.

После уточнения владельцем объёма задачи расширение на платные мероприятия, игровые заявки и автоматическое создание пользователей отложено. Не развивать эти направления до приёмки MVP.

## 2. Состояние GitHub и зависимости

Снимок dev: `20743b63d98351e606756fd5dbef663c3dc08842`. В dev уже централизованно влиты #1336 (head `f4046c3ccf9025d4b43360ad24e08028b4a5084a`) и #1327 (head `000e20222224164dcf70d0a9c2650b72a3b144c8`). #1322 и #1332 ещё не влиты.

| PR | Рабочая ветка | SHA проверяемого кода | Состояние |
|---|---|---|---|
| [#1339](https://github.com/a2ice/mskba/pull/1339) | feat/1320-poll-rsvp-provenance | `6504af726db810308307dfe26a8233dce0dd0549` | Draft, синхронизирован с dev |
| [#1341](https://github.com/a2ice/mskba/pull/1341) | feat/1320-native-poll-mvp | `44041642dbe225532006fac4121ab7eb78bdeff7` | Draft, включает #1339; синхронизирован с dev |
| [#1322](https://github.com/a2ice/mskba/pull/1322) | feature/event-closure-20261209 | `1ab00e3d2372c96e17b3aae8fde0991340f4962e` | Внешняя зависимость, Draft |
| [#1332](https://github.com/a2ice/mskba/pull/1332) | feature/1324-venue-play-rental | `aab8ffd0221e89d41e9abc97bfb19d76db0b1bf8` | Внешняя зависимость, Draft; на момент снимка GitHub mergeable=false |

SHA #1341 в таблице — последняя версия **исполняемого кода**, на которой проведены тесты. Коммит настоящего документа меняет только документацию и будет указан в комментарии к #1320 и #1341; актуальную вершину ветки проверять по GitHub. Не путать новый CI документационного коммита с уже прошедшим тестированием предыдущего SHA.

Порядок центральной интеграции: #1336 (готово) → #1327 (готово) → #1322 → #1332 → синхронизация #1339 и зависимого #1341 с фактическим dev → CI/PG и совмещённые тесты → #1339 → #1341. #1341 нельзя интегрировать независимо раньше #1339: он использует таблицу ownership, terms_hash и изменения доменных обработчиков. Обе ветки оставить Draft до решения управляющего чата; не обходить branch protection, не force-push, не делать merge в dev/main или деплой из этого чата. При изменении dev сверять трёхсторонний diff, не заменять целые общие файлы на старую версию ветки. После merge #1339 при необходимости повторно синхронизировать #1341 и перепроверить CI. Все изменения текущего этапа разработки уже в GitHub.

### Уже интегрированные части эпика

| PR | Ветка | Head SHA | Merge SHA в dev | Результат |
|---|---|---|---|---|
| #1323 | fix/1320-dev-telegram-isolation | 1cbaaf7df476e33db0b007dd7354ec335255e93f | b452b7f60babc9d2e05fca6d5bc5563d536a5089 | Disabled transport fail-closed |
| #1325 | fix/1320-dev-telegram-api-guard | 28bfe118aa2af7de042372d88bd5c46b06bff566 | c7a64380585a86c44097143d0f802f9c6c55c5da | Pin DEV bot и allowlist |
| #1326 | fix/1320-telegram-publication-idempotency | 0781856f5982cdfa02876d5c40c0b0904cc6212e | 6e109cc4a958a8a051aa1abb1446b1d4eac2ded8 | Per-publication job, hash, send marker |
| #1328 | fix/1320-telegram-card-coalescing | 663b8774851e50e30756a9a4f9d09e216dc935b9 | 8fb491720c3690f4873f788741d65b879c3a5bc0 | Debounce |
| #1329 | fix/1320-telegram-publication-backpressure | b214a7154ec82c0e2aaa987027f36eb2f9951d0c | 52beea0f75bd8e99b4ce96128cdea27abf463ce2 | 429, backoff, circuit breaker |
| #1330 | feat/1320-native-poll-foundation | 7862c17655e0e7382aff6ba49dfaf96ed70d75aa | 2227b66d6aee3040d72bcc2da7f7e924f1691e75 | Mode, poll table, sendPoll |
| #1331 | feat/1320-native-poll-receipts | 2fea209482b41b45caaf21664eee8c57c893aeaa | 39b693a5affeceb14de271fee1cdc1e63424fce3 | Receipts и latest vote |
| #1333 | feat/1320-canonical-poll-intentions | ed12ec66a803d9b2fea33adfdae15248642a81b1 | 16b6b2faba3aabe6c2e36b31e964b9a87d662a16 | Canonical identity projection |
| #1335 | feat/1320-poll-rsvp-application | ff5b040a7b18b98682c087495860393158031710 | 6b3ad082d7e20303f6d8e6943d49a5ab32892559 | Initial RSVP via domain handler |
| #1340 | feat/1320-poll-participation-path | 3f81864878d5ef19777d3badbebcbde281fd5494 | cb925f45b806b0404aaf69b70d31142ca2716c91 | Read-only routing policy, не новый writer |

Merge в dev не означает автоматическую готовность production или подтверждённый текущий deploy. Для полной цепочки на сайте необходимы оба оставшихся PR и разрешённое подключение DEV.

## 3. Реализованный механизм

- Стабилизация: aggregate job только fan-out, по одной задаче на публикацию; fresh state при выполнении, content hash, durable send marker, без слепого повторного send при неопределённом исходе. Coalesce 3 секунды (0–10), row lock 120 сек, job timeout 75 сек, backoff 10/30/90, retry deadline дочерних задач 1 час. Transport lock на бота, отдельный cooldown по retry_after, 3 transport failures в 60 сек → пауза 60 сек и сериализованный probe. Сеть не блокирует HTTP webhook/авторизацию; отдельные очереди Redis, новые workers не запущены. Circuit breaker охватывает публикации событий, не все вызовы Bot API.
- Таблицы telegram_event_publications.mode, telegram_event_polls (bot/poll/message ID, generation, status, marker), telegram_event_poll_receipts и telegram_event_poll_votes. Signed webhook и production polling принимают poll_answer; staged polling запрещён. Receipt записывается перед ACK/offset, дубли не меняют голос, устаревшие update_id не перезаписывают новые в одном epoch, пустой option_ids — отзыв. Poll-local epoch после 6 суток тишины — эвристика, не абсолютная гарантия для исторического replay. Неизвестный poll во время недавнего send (60 сек) получает retry 503; позже игнорируется, поэтому длительная гонка/неопределённый send требует сверки.
- TelegramPollVoterIdentity, TelegramEventPollIntentions: существующая связь TelegramAccount → canonical User; блокированные, удалённые, анонимизированные исключаются. Одинаковые выборы из разных групп/алиасов объединяются; разные активные варианты — conflict, без произвольного выбора. Отзыв локален соответствующему опросу. Не создаём аккаунты, не меняем профиль/last_auth_at/согласия.
- #1339: event_participant_rsvp_sources хранит ownership, confirmation_version, terms_hash, vote_ids. Триггер PG/SQLite отзывает ownership при любом SQL UPDATE участника; Set/Join при явном повторном подтверждении неизменного статуса также отзывают право. Writer использует SetEventParticipationHandler(contextual:true), lock user→event→participant, после commit EventChanged. Существующее участие портала/организатора/алиасов не перезаписывается. Только собственный Telegram RSVP можно изменить; явный отзыв всех поддерживающих голосов → left; закрытие/исчезновение опроса не является отзывом. Изменённые условия блокируют старый poll. Миграция 2026_12_09_180000_add_event_poll_rsvp_provenance.php поддерживает PG/SQLite; исправлена повторная миграция через CREATE OR REPLACE FUNCTION с именованным dollar-quote.
- #1341: draft_telegram_publication_mode, редактор мероприятия, prepare handler для новых публикаций, sync card→poll, подпись «Участие (все источники)», background ProcessTelegramPollParticipationJob, stopPoll при начале/отмене/приватности/изменённых условиях, повторная проверка eligibility при send/apply. При закрытии сначала локально запрещаются голоса, затем remote stop; при недоступности Telegram внешний poll может временно оставаться открыт. Новый generation автоматически не создаётся. Старые публикации по умолчанию card, режим существующей пары event/chat не меняется (firstOrCreate).
- #1341 содержит защиту от административного closed_at, sourceBooking, секционной тренировки, предварительной внешней аренды #1332. До интеграции #1332 используется class_exists; заменить на штатную проверку после совместной приёмки. Не изменяет домен аренды, счетов, игровых допусков.

### Ограничения, которые нельзя выдавать за готовность

MVP разрешает poll только для опубликованной публичной будущей бесплатной тренировки с подтверждённым временем и нулевой стоимостью, без игр, брони/sourceBooking, секции и pending external rental. Связанный и готовый аккаунт с verified contact/consent setup. Unknown user, paid/game/team/booking/unsupported flows остаются на портале; #1340 классифицирует, но ничего не записывает. LEGAL-010 открыт и LEGAL-011 частично реализован; не включать автоматическое создание UNCONFIRMED аккаунта из голосования без согласованного onboarding. Native poll публичен в группе; не публиковать raw voter IDs на портале. Срок хранения receipts/удаление данных не определены. Нет гарантии real-time при сетевом отказе, автоматического replacement generation, полноценного ручного reconciliation неопределённой отправки, live Redis/Telegram E2E и нагрузочной приёмки. При исчезновении ранее применённого источника без явного отзыва сохраняется участие. Отдельно оценить на приёмке повторные изменения после rate limit/исчерпания retries, локально принятые голоса на границе старта, частичную доставку card/poll и удаление/закрытие при недоступной сети. Не сбрасывать durable marker вслепую.

## 4. Интеграция с #1322 и #1332

Сверить актуальные diff после централизованного merge, не переносить старые версии целиком.
- JoinEventHandler: сохранить #1322 unexpired() / isClosed() и все invitation/permission/planning guards; #1339 same-status ownership revoke. SetEventParticipationHandler: сохранить #1322 запрет closed, все проверки допуска и #1339 revoke + optional after-commit EventChanged. Проверить, что закрытый event/просроченное приглашение не меняют ответ/ownership, а явное подтверждение приглашения или портала отнимает ownership Telegram. Управляющий актор и финансовые механизмы сохраняют приоритет.
- UpdateEventHandler: #1322 закрытые события не редактируются, #1341 mode forwarding. Event model: closed_at/closed_by_actor_id casts/isClosed и draft_telegram_publication_mode. docs/specification.md объединить обе секции.
- #1332 ExternalRentalClaimEvents связывает черновик с planned_event_id до брони. Не считать booking_id=null достаточным. Проверить pending claim, переход к confirmed booking, detach/изменение условий и соответствующий UI; не создавать RSVP/счета/бронь через Telegram. Новая форма/JS аренды не должны терять mode field при сохранении draft.
- PostgreSQL workflow .github/workflows/rbac-postgresql-migration.yml: сохранить добавления #1336 (global user identifier namespace), #1332 (rental suites), #1339 и #1341 (RSVP, MVP, receipt, publisher), не удалять существующие миграционные и concurrent writer тесты. Telegram тест вынесен в NativeTelegramPollMvpTest.php: EventFirstFunnelTest.php оставлен без Telegram diff. Проверить также UI #1327, реальные Blade/JS формы, оба поддерживаемых сценария публикации.
- После объединения: regression suites EventClosureTest, EventFirstFunnelTest, EventParticipationInvoiceTest, EventParticipationInvitationTest, VenueExternalRentalClaimTest, VenueBookingLifecycleTest, UserIdentifierNamespaceTest, весь Telegram. Добавить именно совместные сценарии ниже, когда схема #1322/#1332 доступна. Это будущая работа, не выполненная проверка.

## 5. Тестирование и состояние рабочих копий

На предыдущих SHA обе ветки проходили полный CI (4290/4293) и PG (1289/1292), но после актуализации обязателен CI новых SHA.

| SHA | CI на момент handoff | PG 16/17 | Environment checkpoints |
|---|---|---|---|
| 6504af726db810308307dfe26a8233dce0dd0549 | [4298](https://github.com/a2ice/mskba/actions/runs/48362256701) выполняется | [1295](https://github.com/a2ice/mskba/actions/runs/48362256859) success | 1078 success |
| 44041642dbe225532006fac4121ab7eb78bdeff7 | [4300](https://github.com/a2ice/mskba/actions/runs/48362625511) выполняется | [1297](https://github.com/a2ice/mskba/actions/runs/48362625446) success | 1080 success |

Локально: MacBook, отдельный detached worktree /Users/dmitrylosev/Projects/mskba-1320-test-44041642, точный SHA 44041642dbe225532006fac4121ab7eb78bdeff7, PHP 8.5.4, PHPUnit 12.5.27, совпадающий composer.lock, SQLite :memory:, array cache/session, sync queue, fake HTTP, временный тестовый APP_KEY. 28 тестов / 119 assertions / exit 0. Первый прогон имел 1 ошибку MissingAppKeyException, устранена временным ключом; основной .env не копировался. Проверены NativeTelegramPollMvpTest, TelegramPollAnswerReceiptTest, TelegramEventPollPublisherTest, ApplyInitialTelegramPollParticipationTest. Команда из изолированного worktree:
```sh
APP_KEY="base64:$(php -r 'echo base64_encode(random_bytes(32));')" \
APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE=:memory: \
CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync MAIL_MAILER=array \
php vendor/bin/phpunit tests/Feature/Telegram/NativeTelegramPollMvpTest.php \
  tests/Feature/Telegram/TelegramPollAnswerReceiptTest.php \
  tests/Feature/Telegram/TelegramEventPollPublisherTest.php \
  tests/Feature/Telegram/ApplyInitialTelegramPollParticipationTest.php
```
PG 1297 включает эти suites. Fake API и явный вызов queued handlers не доказывают работу реального Redis worker или browser/Telegram E2E.

В момент передачи git status --porcelain=v1 --untracked-files=all, git diff --stat и git diff --cached --stat в отдельном worktree пусты; git ls-remote подтвердил оба SHA. Исходные общие worktree имеют несвязанные изменения SPA/генерируемых assets других задач; не коммитить, не сбрасывать и не удалять их. Никаких незакоммиченных изменений эпика в выделенном worktree нет. Рабочие изменения создавались непосредственно в GitHub feature branches, а не в общей локальной копии.

## 6. DEV-бот: фактическое состояние и инструкция подключения

Оператор создал @mskba_dev_bot (MSKBA DEV), Main App https://dev.mskba.ru, fullscreen, добавил администратором в закрытую группу разработчиков MSKBA. Это сообщённые оператором настройки; getMe/getChat/getChatMember/getWebhookInfo ещё не подтверждены. Кандидат ID группы -1005377890348 — **непроверенный**, не использовать как подтверждённый. DEV token сохранён на VDS в ~/.config/mskba-dev/telegram-token с правами 600, не выводился и не установлен в runtime .env. Не копировать в чат, Git, URL логов или CI output. Исторический checkpoint: [7550845002](https://github.com/a2ice/mskba/issues/1320#issuecomment-7550845002).

**Блокер:** VDS CISHost РФ: DNS разрешается, исходящий TCP443 к api.telegram.org (IPv4 149.154.166.110) timeout; read-only getMe дал transport URLError. Проблема [#994](https://github.com/a2ice/mskba/issues/994) открыта. GitHub-hosted runner [diagnostic run](https://github.com/a2ice/mskba/actions/runs/48301686323), ветка diagnostic/telegram-runner-egress-20261209, SHA 09610d66b8783017d2192f54b4dbb619e9c1ab29: 3/3 HTTPS HTTP302, TLS OK, около 400 мс. Это диагностический маршрут, не постоянный runtime proxy. Никаких live webhook/Telegram worker/прокси не активировано.

Решение владельца: основное приложение и DEV остаются в РФ; переезд не рассматриваем в MVP. Предпочтительный следующий вариант — восстановить прямой маршрут с провайдером или отдельный доверенный небольшой VPS за рубежом с CONNECT-прокси без TLS MITM, ограниченным источником VDS и api.telegram.org:443. Обсуждался CISHost Bulgaria от 390 руб/мес и более дешёвый PHP relay на shared от 100 руб/мес; не приобретены, цены исторические, доступность/условия не подтверждены. Shared relay видит токены/данные, поэтому требует отдельной проверки безопасности и правовых условий; не является обычным CONNECT-прокси. Не использовать публичные прокси. [Решение](https://github.com/a2ice/mskba/issues/1320#issuecomment-7551459160).

Порядок действий для управляющего чата (после разрешения оператора):
1. Проверить сеть с DEV PHP-контейнера, firewall, DNS, IPv4/IPv6, TELEGRAM_API_IP/force_ipv4; подтвердить HTTPS и TLS через выбранный маршрут без токена. Если прокси нужен, настроить собственный доверенный маршрут с ограничением адресов/порта/доступа, без логирования секретов. Использовать поддерживаемый TELEGRAM_HTTP_PROXY, не переносить production credentials. Не менять production transport для этой проверки.
2. Защищённым read-only вызовом getMe проверить, что токен принадлежит именно @mskba_dev_bot, записать numeric bot ID (не токен). getChat/getChatMember подтвердить реальный ID группы и права отправки; getWebhookInfo проверить текущий URL/ошибки. Проверить, что production bot и webhook неизменны. Только после независимого getMe задать pin. Не угадывать bot ID из чужого токена.
3. DEV: /var/www/mskba-dev-next, Compose mskba-dev, свои PostgreSQL/Redis volumes; PROD: /var/www/mskba, mskbanew. В DEV server configuration (mode 640, deploy:www-data) задать уникальные TELEGRAM_BOT_TOKEN, TELEGRAM_BOT_USERNAME, TELEGRAM_BOT_DOMAIN согласно текущей конфигурации, TELEGRAM_MAIN_CHAT_ID, TELEGRAM_WEBHOOK_SECRET; TELEGRAM_DEV_BOT_ID, TELEGRAM_DEV_ALLOWED_CHAT_IDS (подтверждённая отрицательная группа и положительные ID каждого согласованного тестера), TELEGRAM_HTTP_PROXY при необходимости. Проверить эффективные значения SocialIntegrationSettings, т.к. DB-настройки могут перекрывать токен/username/domain/chat/secret на границах HTTP/CLI/queue. Пины остаются server-owned. APP_ENV=staging, APP_URL=https://dev.mskba.ru без завершающего слеша. Не распечатывать env/config или токены; перед изменениями сделать защищённый backup.
4. Сейчас CI/deploy требует TELEGRAM_UPDATES_TRANSPORT=disabled. Не ослаблять проверку глобально. Отдельно согласовать fail-closed изменение deploy validation, которое разрешает webhook только с verified independent DEV bot, корректным pin, непустым allowlist и секретом. Проверить, что disabled — no-op configure-updates, webhook отклоняет входящие запросы; staging guard запрещает чужие destinations, getUpdates/deleteWebhook. Не активировать до завершения интеграции и тестов. При активации DEV-only выставить webhook transport и вызвать php artisan telegram:configure-updates в DEV контуре; canonical endpoint https://dev.mskba.ru/api/integrations/telegram/webhook, allowed_updates включает poll_answer, drop_pending_updates=false. Подтвердить getWebhookInfo и signed update. Production webhook никогда не перенастраивать из DEV. Если потребуется остановка — local disabled, остановка DEV consumers; remote deregistration только явно согласованным оператором для подтверждённого DEV bot (guard намеренно запрещает deleteWebhook), не production.
5. Зарегистрировать в DEV TelegramChat только тестовую группу, разрешить publishes_events; проверить allowlist на inbound/outbound, Mini App initData и идентичность тестеров. Не копировать реальные группы/production data для теста. Проверить изоляцию и ресурсы: прошлый snapshot ~2 GiB RAM, 438–440 MiB available, 528–534 MiB swap, root 80%; оба сайта HTTP200, production telegram inbound/background workers по ~65–73 MiB idle. DEV обычная queue и venue-schedule-queue есть, Telegram-specific workers отсутствуют; scheduler опционален. Не запускать новые контейнеры вслепую и не перестраивать PHP на VDS. Измерить текущий бюджет. Настроить ограниченный supervised DEV worker для telegram-background (и inbound при необходимости существующих flows), отдельное Redis окружение, согласовать retry_after > worker/job timeout; проверить scheduler/отложенную задачу закрытия. Не смешивать с очередью production/default. Сначала controlled test, затем стабильное обслуживание по утверждённому лимиту.
6. Провести приёмку ниже, проверить логи без секретов, очередь/failed jobs, состояние VDS, отсутствие сообщений за пределами группы. Зафиксировать реальные poll_id/message_id и безопасные ссылки в эпике; только затем обсуждать production.

## 7. План завершения и критерии приёмки

### A. Центральная интеграция
- [ ] #1322 и #1332 в dev по установленному порядку; синхронизация #1339/#1341, проверка всех конфликтов из раздела 4.
- [ ] Full CI + PostgreSQL 16/17 на актуальных SHA, совместные тесты closure/invitation/invoice/rental/Telegram. Оба PR зелёные и Draft до управляющего решения.
- [ ] Слияние #1339, затем #1341 только централизованно; DEV deployment отдельно разрешён; миграции на DEV, backup/rollback. Card-only сценарии прежние.

### B. MVP на DEV с fake API и реальной очередью до live
- [ ] Создать бесплатную открытую тренировку на будущее с подтверждённым временем, без аренды и игр. Выбрать режим в редакторе, сохранить черновик, перезагрузить страницу, убедиться, что выбор и группы сохранились. По умолчанию card; недопустимые события не позволяют card_with_poll. Проверить новый event и добавление новой группы к опубликованному; существующий режим не меняется незаметно.
- [ ] Режим card: ровно одна карточка, без poll; card_with_poll: карточка, затем ответ-полл с тремя вариантами, один выбор, nonanonymous, revoting. Повторный sync/одновременные изменения не создают дубликаты. Проверить status/message_id/poll_id/hash. Убедиться, что actual queue dispatch и afterCommit отрабатывают с Redis, не только при прямом вызове handler. Ранняя доставка получает 503 в окне и обрабатывается при повторе; дубль не создаёт вторую запись.
- [ ] Связанный игрок: «Пойду» → confirmed, «Подумаю» → tentative, «Не пойду» → left; явный отзыв всех голосов → left только если ownership Telegram. Общие счётчики отражают канонические фактические ответы, а не сырой tally Telegram. Один пользователь в двух группах/алиасах учитывается один раз; conflicting options не меняют состав произвольно. Неизвестный, бот, blocked/deleted/anonymized и неготовый аккаунт не создают участия/нового профиля. При заполненной тренировке RSVP не обходит capacity.
- [ ] Прямое подтверждение на сайте (включая тот же статус) или организатор/приглашение отзывает ownership; subsequent vote/retraction не отменяет ответ. Проверить #1322 закрытие, истечение приглашения, изменение условий/confirmation_version, повторное открытие; не создавать/принимать приглашение автоматически. Платный event, standalone game, командный сценарий, подтверждённая аренда и #1332 pending external claim не меняются через Telegram, счета/платежи не создаются; после изменения стоимости/времени старый poll не применяет участие.
- [ ] Старт, отмена, private/soft delete, изменённые условия, административное закрытие: локально нет новых RSVP, существующее участие сохраняется, stopPoll; если remote unavailable, локальный запрет остаётся, remote status не выдаётся за закрытый до подтверждения. Нет автоматического повторного generation. Не считать закрытие отзывом.
- [ ] Сымитировать 429/retry_after, 5xx/connection timeout, повторное send после неоднозначного результата, успех card и сбой poll. Не блокируются авторизация, default queue и сайт; marker неизвестного send не очищается самовольно. Предусмотреть операторскую сверку фактической доставки до повторной попытки. Проверить восстановление после cooldown, наблюдаемость stale/failed jobs и задержку card updates.

### C. Live DEV и нагрузка
- [ ] Подключить DEV-бот по разделу 6, подтвердить отдельный bot identity, allowlist, webhook secret, Main App, успешный read-only Bot API. Два тестовых аккаунта/браузера, только закрытая группа, без production effects.
- [ ] Повторить B с настоящим Telegram: организатор публикует, игрок голосует/переголосовывает/отзывает, портал меняет статус, карточка обновляется, опрос закрывается. При наличии второй согласованной тестовой группы проверить дедупликацию. Убедиться, что Telegram native tally и общий состав сайта могут различаться, а UI это ясно объясняет.
- [ ] Измерить до/во время нагрузки latency страницы/Mini App/авторизации, время обработки webhook, backlog и возраст задач inbound/background/default, RAM/swap, ошибки/429. Согласовать численные пороги до теста; не объявлять нагрузочную приёмку без измерений. Проверить повторное восстановление сети и остановку DEV consumers. Без дублей, утечки токенов, изменения production webhook или публикации в реальные группы.
- [ ] Обновить тестовый реестр и docs/dev-infrastructure/README.md по факту; записать реальные доказательства E2E. Только после приёмки отдельное решение о dev→main, rollout/rollback, smoke production и system_update по правилам проекта. #994 не закрывать без отдельной production диагностики.

### D. После MVP, отдельными согласованными задачами
Расширить на paid/game/admission с явным подтверждением стоимости и командных полномочий, учесть LEGAL-010/011 и onboarding незнакомых голосующих, политику удержания/удаления receipts, разрешение конфликтов, замену poll generation, операторский reconciliation, более надёжную доставку при исчерпании retries и дополнительные UX улучшения. Не блокировать первый рабочий релиз необязательным расширением, но безопасность, отсутствие обхода финансовых ограничений и проверяемость доставки остаются обязательными.

## 8. Источники и передача
Эпик [#1320](https://github.com/a2ice/mskba/issues/1320), [#994](https://github.com/a2ice/mskba/issues/994), [routing notes](poll-participation-routing.md), docs/dev-infrastructure/README.md, docs/reports/telegram-network-incident-2026-09-05.md, docs/legal/compliance.md, docs/specification.md, PR #1339/#1341 и ссылки на CI выше.

Следующее действие управляющего чата: прочитать этот документ, проверить актуальные SHA/CI и статус #1322/#1332, продолжить с A, не начинать эпик заново. Документ фиксирует план, не утверждает, что пункты A–D уже выполнены. При передаче никаких новых функциональных задач, merge или деплоя не выполнялось.
