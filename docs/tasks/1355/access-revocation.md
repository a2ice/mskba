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
