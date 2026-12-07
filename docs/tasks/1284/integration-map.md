# Schedule Studio — карта текущих интерфейсов DEV
07.12.2026. Проверено по исходникам удалённой ветки dev: 5cd110fd02c7688c601382c9d7149c193b0efc0d. Это инвентаризация маршрутов/потребителей, не браузерная проверка каждого экрана на развёрнутом dev.

| № | Сценарий | Текущая реализация | Решение |
|---|---|---|---|
| 1 | ЛК площадки: расписание | account.venues.schedule.edit/update; /account/venues/{alias}/schedule; AccountController::editVenueSchedule; mskba_app edit.blade.php tab schedule + partials/editor-schedule.blade.php; legacy account/venue-schedule + partials/venues/schedule-editor | Полноценный edit; базовые правила, исключения, наследование, цены, аренды; существующие ACL/handler |
| 2 | ЛК площадки: условия и редактор площадки/зала | account.venues.edit, account.venues.conditions.edit, VenueCourtSettingsController::updateSchedule; booking-policy | Подключить общую сетку в местах настройки графика/цен; остальные настройки политики сохранить |
| 3 | Публичная карточка площадки | venues.show; обе темы pages/venues/schedule-fragment.blade.php | Встроенная сетка по залам; не превращать информационные часы без аренды в доступные для брони слоты; внешнее обновление и unknown сохранить |
| 4 | Публичная карточка отдельного зала/корта | venues.courts.show; тот же schedule-fragment с выбранной зоной | Встроенный режим, фиксированный зал, без селектора; публичные мероприятия |
| 5 | Попап конкретного дня | mskba_app pages/venues/partials/rental-day-dialog.blade.php; venue-detail.js; legacy venue-day modal | Компактная сетка заданного дня; прежние price quote, duration/step, booking_group, персональные условия и guest flow |
| 6 | Попап «Арендовать зал/площадку» и ссылки из описания | rental-search-dialog.blade.php; venue-rental-search.js; venue-description-lightbox.js; venue-rental-search-logic.js | Сохранить выбор залов/периода и поиск; заменить результаты/выбор времени компактной сеткой, не терять requestable и stale |
| 7 | Отдельная страница расчёта аренды | /venues/{venue}/rental; venues.rental.show/quote/status; rental-quote.blade.php обеих тем | Сетка выбора времени; сохранить серверный quote, половины зала, скидки, купоны, условия и платежи |
| 8 | Создание/редактирование мероприятия: расписание и «Посмотреть цены» | event-draft-editor.js; shared event-rental-price-preview.blade.php; rental-search/day dialogs; VenueController preview | Компактная сетка price preview или select; вернуть выбранные дату/время/зал родителю; не создавать аренду при простом выборе |
| 9 | Event-first: выбор аренды из мероприятия | event-first-show.blade.php → events/partials/rental-selection-dialog.blade.php; events.booking.quote/store | Компактная сетка в контексте мероприятия, сохранить связку Event/Booking и шаги расчёта |
| 10 | Filament: вкладка «Расписание» площадки | VenueResource::Tab('Расписание'); VenueWeeklyScheduleForm; VenueBackofficeEditor | Полноценный edit на общих данных, сохранить права backoffice и отдельную семантику недельного графика |
| 11 | Filament: график отдельного зала | CourtsRelationManager::editCourtSchedule, toggle override | Компактный edit с наследованием; не записывать override до явного изменения |
| 12 | Filament: тарифные сетки площадки и зала | VenueTariffModal::forVenue (в аренде и расписании), ::forCourt; EditVenueTariffs | Общая сетка в контексте тарифов; цены за шаг, целые копейки, whole/half, минимальные тарифы и сложные правила сохраняются |
| 13 | Legacy admin: расписание площадки | admin.venues.schedule.edit/update; AdminVenuesController::editSchedule; mskba_dark pages/admin/venue-schedule.blade.php | Заменить редактор или подключить тот же компонент через адаптер; проверить фактическую доступность маршрута и роли |
| 14 | Входящие и мои заявки, карточка/диалог | account.venue-bookings.index/inbox/show; account.venue-bookings.conversation.*; account.rental-conversations.*; venue-bookings/index/show | Не заменять список и переписку сеткой; общие карточки/действия, переход «В расписании» с выбранной группой |
| 15 | Дашборд: мои заявки / входящие | MyRentalRequestsProvider, VenueRentalInboxProvider | Сохранить виджеты/ссылки, добавить контекстный переход; не заменять календарём |
| 16 | Filament: реестры аренд/предзаявок и история площадки | VenueRentalBookingResource, VenueRentalBookingsRelationManager, VenueRentalPreRequestsRelationManager, VenueRentalInterestsRelationManager | Сохранить реестры, аудит, финансовую историю; открывать расписание для контекстной работы |
| 17 | Каталог площадок: фильтр аренды | shared components/venue-catalog-rental-filter.blade.php | Это чекбокс, не календарь; оставить. Проверить соседние фильтры периода/доступности, если они вызывают общий picker |
| 18 | Связь существующей аренды и мероприятия, перенос, коллективная аренда | events.booking.link/attach, account.venue-bookings.event.link/attach/create/reschedule, venue-rental-coordinations | Сохранить workflow; использовать компактный picker только там, где действительно выбирается время; отдельная ручная проверка |
| 19 | Турнирное расписание | tournaments.schedule.preview/apply | Другая предметная модель; не заменять календарём аренды автоматически |

## Порядок
1. Принять v3, проверить темы и responsive; выделить общий Vue-компонент и адаптеры, без mock логики в портале.
2. Основной read-only маршрут: карточка зала и дневной попап; паритет цен, внешней занятости, групп и правил booking.
3. Полноценный edit ЛК площадки/зала: ACL, точечные/массовые команды и внешняя аренда.
4. Заявки и диалог: штатные booking action state, переходы, optimistic concurrency, cancellation assessment, Reverb/refresh, сохранение позиции.
5. Публичный сценарий аренды, EventPreview и гостевой intent, event-first и draft selection.
6. Filament и legacy: общая сетка через тематические адаптеры, не удалять старые формы/списки до подтверждённого паритета.
7. Проверка всех потребителей по матрице реальных маршрутов, тем, ролей и источников; CI → dev. Production вне объёма.

Важно: перечень отражает обнаруженные потребители в коде; доступность страниц и feature-флагов, права и состояние реальных данных требуют smoke на dev. Не заменять калькулятор оплаты, чат, историю, реестры заявок, турнирный планировщик и простой информационный график слепо одной таблицей.
