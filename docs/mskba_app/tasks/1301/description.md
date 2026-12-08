# #1301 — Лендинг приглашения и интерфейсы управления

Родительский эпик: #1202. Принятая ревизия UI Studio: event-invitation-landing r1, fingerprint `51dd37a80c67ab9d435809f55fd536f91ae367adf0a9ca7cee7bfa357e6eab49`.

## Реализовано в рабочей ветке
- Внешнее приглашение: общий Blade-компонент с адаптивным hero, реальными данными, штатным layout и существующими формами ответа/онбординга. Доступ к обсуждению пока ограничен действующими серверными правилами.
- Персональные приглашения и фактические участники: общая адаптивная раскладка `participation-management.css`, штатные panel/button/field-group/badge, отдельные блоки выдачи ссылки, поиска и списка. Сохраняются проверки выдачи, QR, перевыпуск и отзыв.
- Личный кабинет: scoped theme tokens, интервалы и поля личного обсуждения; общий contracts workspace не изменяется.
- Breadcrumbs: штатные подписи маршрутов, название мероприятия и текущий раздел для управления; для предварительного мероприятия в friendMode сохраняется безопасный переход в Мои приглашения. Добавлены два feature-теста для app theme.

## До завершения PR
- Проверить на реальном браузере адресный и внешний лендинг, попапы, отказ и доступ к обсуждению; пройти полные регрессионные проверки.
- Архивировать принятую ревизию, выполнить полный CI, проверить мобильные состояния и реальные приглашения на DEV после merge. Не переносить демонстрационный JS/UI Studio layout. Не публиковать в main.

## Дополнительные правки
- Страницы счетов и предпросмотра: общие карточки управления, адаптивная сводка сумм, штатный select, интервалы формы и корректная цепочка навигации. Права и финансовая логика не изменены.
- PostgreSQL CI #1216: два новых теста breadcrumbs исправлены для допустимых пробелов в Blade HTML; фактическое содержимое breadcrumbs подтверждено логом. Повторный прогон обязателен. Отдельная ранее известная ошибка staff title missing не входит в эту правку.

## Интеграция входящего лендинга
- Адресное приглашение использует общий лендинг в штатной оболочке портала; действующие формы остальных типов и исходящих приглашений сохранены.
- Ответы, согласие со стоимостью и доверенной связью отправляются штатным обработчикам; нативные модальные окна, результат принятия инициируется серверной flash-отметкой, приглашение друга зависит от canInviteFriend. Предварительные приглашения и допуск в пул не приравниваются к окончательному участию.
- Причина отказа (до 300 символов) сохраняется в истории отказа транзакционно, не меняется при повторном отказе; внешняя причина привязана к ревизии session intent и подтверждается после онбординга.
- Пролог доступен в контексте действующего приглашения: адресное — только получателю; внешнее — по проверенной серверной сессии с токеном. Гостю только чтение; запись с подтверждённой идентичностью и контактом. Проверки доступа выполняются повторно при записи; отчёты, участие и управление не открываются этим грантом. Личный диалог остаётся отдельным.
- Добавлены регрессионные тесты на реальный app-лендинг, доступ к приватному прологу, отзыв и отказ с причиной. PHP lint и diff check пройдены; CI и визуальная проверка ещё не подтверждены.

## DEV visual acceptance fixes
- External response actions use explicit form association, no inherited column layout. Responsive action row and hero reserve for long event titles.
- Secondary hero hover/active surfaces retain readable white text; sticky controls keep theme variants.
- Shared chat composer has a separate bordered editor surface; shortcut hint is below it, with existing form, actions and keyboard bindings retained.
- Invitation venue address uses AddressDisplayFormatter with structured city/street/building and the existing venue-map-dialog trigger/context; no parallel map implementation. Added app recipient regression assertions.
- Price explanation: shared event-comment-tooltip beside participant price, hover/tap/keyboard; estimated share wording only for participant_cost_auto, fixed-price wording otherwise, no hint for free or unspecified cost. Financial calculation unchanged.
