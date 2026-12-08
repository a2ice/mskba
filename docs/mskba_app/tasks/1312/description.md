# 1312 — Telegram Experience

Согласовано 8 декабря 2026 года. Telegram Browser — обычный сайт и существующий лёгкий онбординг. Mini App — авторизация по серверно проверенному initData. OIDC не требуется.

## Этап 1

- Общий AppViewport, browser fallback, динамические Telegram insets.
- Общие sticky offsets, нижняя навигация, попапы, FAQ, уведомления.
- Универсальный AppLoadingLayer и отдельный entry Mini App: загрузка, ошибка, retry, целевой переход без промежуточного guest shell.
- Сохранение существующего backend auth и onboarding, никаких новых полномочий.
- JS/PHP regressions и CI.

## Диагностика

На Production в nginx за последние 2 часа обнаружены 1 POST /integrations/telegram/auth с HTTP 499 и 1 с HTTP 200; в доступном выводе PHP-FPM явных timeout-сообщений не обнаружено. 499 подтверждает закрытие запроса клиентом, но не устанавливает причину. Порог XHR остаётся 15 секунд; серверный timeout и производительность не считаются исправленными. Для следующего воспроизведения нужны точное время, статус запроса и замер серверных стадий без сохранения initData или персональных данных.

## Приёмка

1. Обычный браузер/Telegram Browser: нет дополнительного Mini App padding и автоматического auth.
2. Mini App iOS/Android: шапка и context/sticky ниже Telegram controls; dock выше system navigation; поворот, изменение safe area, клавиатура.
3. Запуск: сначала только loading, при успехе целевая страница, при ошибке центрированное сообщение и retry.
4. Deep link event_invite/invitation/event сохраняется при повторной попытке; при неразрешимом контексте не переносить пользователя на welcome.
5. Обычный onboarding, guest/read-only сценарии и прежняя авторизация работают.
6. Проверить светлую и тёмную темы, обычный браузер и реальные Telegram clients. JS fixture tests не заменяют эту проверку.

DEV first. Production без отдельного релиза не изменять.
