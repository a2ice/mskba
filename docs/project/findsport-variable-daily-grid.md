# FindSport: переменная дневная сетка и импорт произвольного ID (Task 313)

## Причина сбоя и исправление

В первой интеграции Basketpoint (#4805) было 34 интервала по 30 минут
(07:00–24:00). Сервис сохранения снимка предполагал, что **любой**
FindSport всегда имеет 34 слота, а импорт и автоматическое обновление были
ограничены внешним ID 4805. Источник «Много Спорта» (#5768, зал #10997)
возвращает 48 интервалов по 30 минут (00:00–24:00): предпросмотр работал,
но сохранение сообщало «ожидалось 34».

Исправления:
- Сохраняем неделю из **семи последовательных дней** с единой
  непрерывной сеткой 30 минут от фактического первого слота до фактического
  конца дня, от 1 до 48 слотов за день. Счётчик, границы, длины,
  заполненность и соответствие залу проверяются; дырки и
  неодинаковое количество слотов по дням отвергаются.
- Идентификатор FindSport берём из настроенного источника; разрешён
  только совпадающий URL `https://findsport.ru/playground/{id}`.
  Привязка к одному залу источника, проверенный статус и основание доступа
  остаются обязательными; любые другие хосты запрещены.
- Действие «Применить к расписанию MSKBA» доступно и для других
  корректных источников. Часы зала берутся из сохранённого снимка:
  для #5768 — 00:00–23:59 (граница 24:00 в редакторе показывается
  как 23:59), для #4805 — 07:00–23:59. Брони не создаются.
- Для площадки с одним залом обновляются и часы площадки. Если залов
  несколько, изменяется только связанный зал, часы площадки и других
  залов не перезаписываются. Исключение расписания родительской
  площадки требует отдельного разрешения конфликта, а не тихой перезаписи.
- Дневной попап охватывает фактическое время источника, включая
  00:00–07:00 даже если весь день занят.
- Пятиминутное ограничение фонового запроса на открытии попапа
  сохраняется и действует отдельно для каждого применённого источника.

## Регрессия
- Basketpoint 34×7=238: сохранение, применение, цены и занятость неизменны.
- «Много Спорта» 48×7=336: сохранение, применение, закрытый день,
  цены, отображение 48 слотов и ночного диапазона.
- Дефектная неделя (пропущенный слот) отклоняется без изменений БД.
- Импорт не затрагивает несвязанные залы, заявки или production.


## Variable source and native steps (2026-12-05)

APIA Arena (FindSport 3435, schedule 6235) supplies 5-minute cells from
06:00 to 24:00, with a 60-minute minimum. The source grid and the native
rental step are independent. The supported minute steps are divisors of
1440 from 5 through 240; the source must have complete, contiguous daily
coverage over its reported opening interval. Seven-day snapshot metadata
and price units store the actual source step.

The native calendar uses the court's configured step or inherits the
venue policy step (30 minutes only as the no-policy fallback). Imported
prices are projected onto the native grid; finer source cells are summed,
coarser cells are allocated by overlap. Unknown or incomplete coverage
never becomes free; any occupied subinterval blocks the whole native cell.
The configured minimum duration is not lowered, and the provider minimum
is enforced, rounded up to a native step. Existing reservations, manual
price overlays and the venue policy remain untouched.

Regression: 5-minute source x 216 slots x 7 days; 15-minute native grid x
72 slots x 7 days; a booked 5-minute subinterval blocks the 15-minute cell.
3500 RUB/hour gives 875 RUB/15 minutes without cumulative ruble rounding.
The original 30-minute rounding rule and 30/60-minute cases are retained.
