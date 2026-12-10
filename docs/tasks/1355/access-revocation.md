# 1355 — Отзыв авторизационного доступа при объединении (этап 1, draft)

[Issue #1355](https://github.com/a2ice/mskba/issues/1355). Связан с draft PR #1358 (два независимых диалога).

## Реализовано

- UserIdentityMergeAccessRevoker вызывается внутри существующей транзакции ResolveUserDuplicateHandler до смены canonical_user_id; обрабатываются все физические записи присоединяемой группы. Отзываются пароль, remember token, Sanctum tokens и DB sessions. Сессии и credentials основного аккаунта не меняются.
- Новый nullable identity_authentication_revoked_at отделяет бизнес-историю identity от права авторизации. Миграция не отзывает доступ исторических alias автоматически: обратная совместимость для прежних объединений сохраняется до отдельного согласованного решения.
- IdentityUserProvider исключает отозванные записи из session / remember / credential retrieval; middleware проверяет свежий физический аккаунт перед канонизацией. Запрет также проверяется при password login, password recovery, mobile token authorization, Telegram/VK authentication. Filament canAccessPanel проверяет физическую запись. Подтверждённые контакты источника сохраняются, но исключаются из password recovery и delivery email/Telegram. Обычная публичная история и relations сохраняются.
- Тесты: 96 tests / 804 assertions (Identity, password, Telegram, VK, мобильный API), сборка Vite успешна. Первая расширенная проверка упала на отсутствии manifest в новом worktree; после сборки повторная проверка полностью зелёная. Реальных слияний не выполнялось.

## До готовности к merge

Не сливать отдельно в dev: это промежуточный security draft.
1. Проверить все оставшиеся каналы действий (включая Telegram bot callbacks, link challenges, pending contact verification и recovery flows), запросы начатые до объединения, гонки role/credential/merge и выдачи session/API tokens, PostgreSQL concurrency.
2. Реализовать явное повторное подключение авторизационных способов источника без восстановления доверия ко всей alias. Проверить защиту от потери последнего способа входа основного аккаунта, включая self-service Telegram; определить UX повторной привязки и отображение исторических контактов. Исторический доступ уже существующих alias пока не изменён.
3. Защищённое присоединение к собственному confirmed superadmin: повторное подтверждение собственным паролем инициатора, строгое направление, проверка всех альтернативных входов; существующий запрет на protected roles пока сохраняется.
4. Объединить изменения с #1358 и UX дублей, проверить конфликты с актуальным dev, CI/PG 16+17, браузер и DEV. Интеграция ранее согласованных #1352/#1354 после готовности; production отдельно.

## Продолжение — защита последнего входа и повторная привязка

- UserIdentityMergeAccessPolicy запрещает удалять единственный существующий способ входа. Для self-service требуется сохранённый способ входа основного аккаунта. Административное объединение двух записей без способов входа не запрещено; blocked остаётся blocked. Проверяется наличие локального пароля с идентификатором или привязки Telegram/VK, а не доступность внешнего провайдера в данный момент.
- RevokedSocialBindingRelinker переносит только конкретную подтверждённую Telegram/VK привязку на физический основной аккаунт обычного пользователя. Отозванная запись, её пароль, токены и остальные способы авторизации не восстанавливаются. Допускается только новый server-issued link flow, начатый после отзыва, в основном аккаунте. Старые bot challenges и OAuth flows, включая legacy без issued_at, не подходят для повторной привязки. Привязка через старый подписанный Telegram widget без server-issued link flow не восстанавливает отозванный доступ. Для привилегированных аккаунтов повторная привязка пока закрыта до отдельного step-up.
- Закрыты прежние Telegram callback/poll paths и начало/завершение проверки контакта на отозванной физической записи. Исторический email/телефон остаётся недоступным для входа и восстановления; отдельный сценарий повторной проверки этих контактов ещё необходим.
- Тестовые фикстуры, где основной аккаунт по сценарию должен иметь рабочий вход, теперь детерминированы (factory ранее случайно выбирала username/password). Добавлены тесты rollback при потере последнего входа, старого и нового Telegram bot link, VK flow, отозванной Telegram привязки.
- Расширенный локальный прогон: 571 tests, 4692 assertions, 1 skipped, 0 failures. В том числе Identity, Contact, Filament, Telegram login, bot callbacks, polls и VK. Browser/real Reverb и PostgreSQL concurrency не проверены. Этот PR остаётся draft, пока не выполнена оставшаяся проверка параллельной авторизации, защищённого присоединения и повторной привязки privileged destinations. Реальные аккаунты и DEV/prod не изменялись.

## Privileged direction — local draft, not ready for deployment

Added a dedicated Filament confirmation page and a CSRF-protected POST endpoint. The primary is selected on the server and cannot be changed by form data. The domain only accepts a confirmed canonical superadmin acting on their own account, with a fresh check of the primary's own non-temporary credential under the merge locks, rate limiting, and explicit confirmation. SYSTEM, a superadmin source, blocked accounts and self-service remain prohibited for this path. No candidate credential is requested. The common revocation service is used; the decision records whether own-credential confirmation took place.

The duplicate table now explains unavailable merges, has compact default columns and links/actions in the comparison dialog. Existing 29 tests / 192 assertions passed. The dedicated new privileged-path tests were not written because the remote tool rejected the operation. Do not merge: those tests, parallel authentication audit, privileged re-linking, email/phone re-verification, combined CI and browser acceptance remain outstanding. This local work is not deployed.

## Agreed correction — contacts and existing provider bindings are retained

This section supersedes earlier mandatory re-link/re-verification requirements.
The canonical identity combines unique contacts, preserves verified evidence and
retains a single preferred primary contact. Duplicate contact values are
normalized; the verified row wins and duplicate rows remain soft-deleted history.
Provider account IDs are distinct and multiple Telegram/VK bindings are retained
on the root. Existing provider bindings have priority over newly inherited ones.
Previously verified contacts do not require new verification. Source passwords,
remember cookies, sessions and API tokens remain subject to revocation.

The confirmation screen now lists contacts and provider bindings on both sides.
Dedicated contact consolidation tests: 3 tests, 23 assertions, PASS.
Combined regression selection: 46 tests, 282 assertions, PASS.
The previous access-revocation / Telegram link test selection has 10 tests,
83 assertions and 5 failures. Those five expect the superseded no-inheritance
or mandatory re-link rules. Do not treat this as a full green suite.
The specialized authorization test update and protected-merge test write were
previously blocked by the remote tool. Finish the current regression expectations,
protected merge checks, session boundary verification and combined CI before
pushing/merging a ready version. No DEV or production deployment.
