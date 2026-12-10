# 1386 — Mobile fields and sticky actions

## Причина

iOS Safari увеличивает focused editable controls с размером текста меньше 16px. Локальный textarea черновика задан 14px, вопреки общему стандарту. Детектор клавиатуры не классифицирует масштабирование как клавиатуру. Footer также ошибочно учитывал keyboard inset как подъём над ней.

## Реализация

Общий мобильный стандарт текста в app.css, защита от обычных локальных overrides; сохранение pinch zoom. Общий opt-in data-app-keyboard-hide использует существующее состояние клавиатуры, переход 240ms, inert и reduced motion. Редактор черновика и sticky save privacy. Не менять local Apply/submit semantics, контекстные панели, legacy.

## Приёмка

На DEV, iPhone Safari и Telegram Mini App: в описании черновика и других текстовых полях нет auto-zoom, нижний dock и sticky Save/Publish уходят вниз при появлении клавиатуры и возвращаются после её закрытия, переходы между полями не вызывают вспышек, Apply остаётся доступен, сохранение/публикация работают. Проверить privacy save, светлую/тёмную палитры, пользовательский pinch zoom и desktop. Автотест проверяет opt-in inert; физическая приёмка пока не выполнена. Не выпускать текущий release до проверки.
