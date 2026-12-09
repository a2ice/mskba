# 662 — Аудит соответствия UI Kit

Дата: 09.12.2026. Срез исходников dev: 8fb491720c3690f4873f788741d65b879c3a5bc0. Накопительный PR #1327. [Гайдлайн](../../../specification/ui-design-system.md). Анализ, не реализация. Не менять backend/права/маршруты; учитывать параллельные PR перед исправлениями.

## Правила
- Редактируемые поля на мобильном: computed font-size >=16px, включая textarea, date/time, predictive inputs. Не запрещать pinch zoom через viewport. Подписи/placeholder/checkbox и неинтерактивный текст проверять отдельно.
- Native select: select-control, Tabler chevron-down 20px, отступ справа 16px, padding-inline-end 48px; forced-colors fallback. Не заменять поисковые/множественные контролы механически.
- Обычные карточки и формы: padding 24 desktop / 20 mobile; компактные строки 16. Карточка с фото может иметь нулевой внешний padding и отдельное тело; исключение не считать дефектом.

## P1 — мобильный фокус, общая защита от зума
Статические кандидаты (CSS declarations, не подтверждение фактического iOS zoom):
- venue-editor.css: .app-venue-editor__field input/select/textarea и time range — 14px; редактор площадки, расписание, review dialogs.
- player-profile-workspace.css: .app-player-workspace__field — 14px; профиль игрока и генерация.
- account-confirmation.css: .app-account-contacts__verify input — 14px; подтверждение контактов.
- context-dialogs.css: .app-context-help__lookup input, .app-context-help__ask select/textarea — 15px.
- mobile-context-filters.css: mobile filter preview/global search input — 14px.
- play-interest.css: venue autocomplete и date expiry — 14px; фильтры интересов select 14px.
- shop.css: shop search 14px; catalog-controls.css: shop/venue filters select 13px, search 12px; venue-catalog.css filters 14px; category.css filters 13px; account-collection.css filters 13px.
- privacy-distribution.css: onboarding selector select 14px; ManagementStudio.vue meta select 12px.
Проверить computed styles на видимом/раскрытом контроле, включая динамически созданные поля и каскад. Затем общая mobile защита + точечная корректировка конфликтующих правил, без изменения desktop и размеров checkbox/radio.

## P2 — аренда и простые страницы
| Место | Наблюдение |
|---|---|
| /venues/27/rental, rental-quote.blade.php:68,101 | Браузером подтверждены 2 select с собственным app-rental-pricing__select-wrap, без SVG; 16px уже соблюдены. Исторический preview использует legacy card-body — проверить состояние после перехода из информационного предложения. |
| account.venue-bookings.event.create, venue-bookings/event-create.blade.php:17–79 | bare panel формы и сводки, ошибки без композиционного padding; 2 select-control без SVG. Проверить достижимость legacy create vs draft flow. |
| events/booking-quote.blade.php:17 | bare panel; проверить padding в контексте фактической страницы. |
| events/interest-thread.blade.php:23,33,65,86,112 | bare panel, формы/чат; проверить все состояния. |
| venues/event-interests.blade.php:15,32,45 | bare panel списка, пустого состояния и заголовка; проверить фактический padding. |
| venue-bookings/show.blade.php | 7 кандидатов select без штатной стрелки: удержание, выставление счета, подтверждение оплаты и пр. |
| rental-information-compose.blade.php | 2 select с legacy form-select, альтернативы времени/зала. |
| venues/booking-policy, courts, invoice-templates, interest-group | кандидаты select без стандартной обертки/стрелки; invoice-templates inline padding 16px вместо стандартной карточки — проверить. |
| venues/pre-requests/show, rental-coordinations/show, rental-inquiry-guest/resume | пройти весь flow, ошибки, менеджерские контакты, запрос и переписка; не считать автоматически дефектом. |

## P3 — прочие селекты/простые экраны
Статические кандидаты: account/support-ticket-conversation (2), favorites (2), teams (2), player-generation-fields (4), player-profile-workspace (4), events/event-first-show (1), events/unscheduled (1), admin/account-dashboard-widget-form (5), shared tariff-grid (3) и tariff-grid-range (3), account-my-events (2), group-offer-form (3), invitations-index (3), special-terms-content (7), historical-game-corrections (3), event time/policy fields, invoice-composer; schedule-studio ExternalRentalPanel (2), IntegrationPreviewPanel (1), ManagementStudio (7). Уточнить активную тему, достижимость, компонент и исключения до исправления. Не переносить изменения на Filament без отдельного основания.

## Браузерный smoke (реальный dev, Chrome mobile emulation 390×844, DPR 3, без авторизации)
- /venues/27/rental: 16px для видимых редактируемых контролов; два нестандартных select, SVG отсутствует; видимых текстовых panel с padding-left <8px не обнаружено.
- /venues, /shop, /news (redirect /feed): видимых полей <16px нет в исходном состоянии. Фильтры не раскрывались; нулевой padding внешних карточек каталога/новостей сам по себе не дефект (отдельный контентный body).
- viewport width=device-width, initial-scale=1, viewport-fit=cover; ограничение zoom не обнаружено на этих страницах.
- Не проверены iOS Safari на устройстве, авторизованные/ролевые сценарии, открытые попапы, скрытые вкладки, 320/360/768/1440, темная тема, Mini App. Не заявлять, что все дефекты найдены или iOS zoom воспроизведен.

## Критерии приемки следующих правок
1. Составить ролевой маршрут guest/user/manager и пройти create/quote/inquiry/invoice/booking/event; не создавать реальные заявки/платежи на проде.
2. Автоматический DOM аудит computed font-size, select wrapper/chevron, horizontal overflow, padding обычных панелей; фиксировать только видимые активные контролы. Проверить открытые шторки и попапы, 320/360/390/768/1440.
3. Реальное iOS Safari: focus/blur input/textarea, появление клавиатуры, отсутствие автоматического zoom и сохранение pinch zoom. Дополнительно Telegram Mini App.
4. Сохранить обработчики, name/id, data attributes, права и состояние форм. CI + визуальная приемка; перед merge сверить актуальный dev и параллельные PR.
