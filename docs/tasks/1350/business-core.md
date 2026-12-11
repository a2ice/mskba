# BusinessCore — первый запускаемый кандидат

Основание: 237 бизнес-контрактов в [business-test-plan.md](business-test-plan.md). Сборка от 754bfda324c4e050faae7f83846185758f5f1448, dev fc2aa1e8fdbc18d34d003926a51fdf5c782afb5d. Это **отдельный кандидат**, не доказательство покрытия и не новый release gate. Полный suite остаётся штатным; excluded tests не удалены и не отключены из CI.

## Запуск

Из корня репозитория после установки зависимостей:

```bash
php tests/business-core.php --list-tests
php tests/business-core.php --php
php tests/business-core.php --js
php tests/business-core.php --all
````

Селекторы привязаны к фактическому namespace/class/method, проверяются перед запуском. Полные маленькие/значимые suites сохранены целиком, крупные представлены выбранными методами. Тестовые data providers могут дать несколько runtime cases. Скрипт не меняет phpunit.xml, jobs, protection, production code или flags. PostgreSQL scripts из существующего workflow rbac-postgresql-migration.yml сохраняются в штатной проверке, не входят в SQLite BusinessCore.

## Состав первого прохода

| Область | PHP файлов | Историческая оценка PHP методов | JS файлов | Историческая оценка JS методов |
| --- | ---: | ---: | ---: | ---: |
| ID | 26 | 162 | 4 | 14 |
| ACL | 6 | 23 | 0 | 0 |
| EV | 9 | 68 | 2 | 9 |
| TR | 7 | 26 | 0 | 0 |
| RENT | 18 | 101 | 9 | 34 |
| FIN | 10 | 71 | 0 | 0 |
| ACQ | 7 | 47 | 0 | 0 |
| PRO | 5 | 32 | 2 | 7 |
| TEAM | 9 | 34 | 0 | 0 |
| PLAY | 4 | 44 | 0 | 0 |
| VEN | 11 | 104 | 2 | 7 |
| TG | 9 | 87 | 0 | 0 |
| MSG | 6 | 43 | 3 | 24 |
| COM | 6 | 38 | 0 | 0 |
| CMS | 12 | 63 | 2 | 17 |
| SYS | 12 | 55 | 3 | 14 |
| Всего | 157 | 998 | 27 | 126 |

Оценка берётся из исторического inventory + delta, для изменённых целых файлов может отличаться от текущего факта; не является результатом PHPUnit. 253 явно указанных PHP методов, 118 целых PHP suites. Указанная область — принадлежность риска, **не подтверждение всех ID группы**. Исторический baseline 3767 включает другие типы тестов, поэтому сравнение только ориентировочное.

## Принцип и обязательные пробелы

Первый контур концентрируется на реальных мутациях, отказах, владении, транзакциях, приватности, событиях, оплате и внешних контрактах. Некоторые существующие узкие тесты ещё не включены, в том числе mobile registration/confirmation/settings и часть отдельных privacy/consent branches; legacy identity proof/revocation; personal notes/tags и текущий общий поиск; часть staff revisions, ACL/contract expiry and commercial access; external provider variants, queue and PG concurrency; tariff grid, external schedule geometry, special price/coupon matrix, billing/hold defaults; acquisition/invitation attendance/registration variants; publication/Telegram provisional vote and delivery paths; editor versioned content, media and other UI/operational contracts. Они остаются в полном наборе до проверки соответствующих ID и замены. Не считать тесты, оставленные вне этого запуска, ненужными. Не сокращать через отключение тестов в штатном CI.

Следующий этап: фактический --list-tests, запуск кандидата, групповой diff с полным набором, покрытие каждого risk ID/недостающие тесты, проверка клиентских и PostgreSQL сценариев. После этого удаление прежнего покрытия и перевод CI, только с подтверждённым gate. Не увеличивать число методов без уникального инварианта.

## D20 — более узкий кандидат

43 ранее целых PHP suites заменены выбором конкретных сценариев. Три точечных дополнения (PersonalCatalogFilter, native poll E2E, current rental policy editor), а также обязательные проверки необратимого удаления identity и wallet blockers. Состав v2:

| Область | PHP файлов | Оценка PHP методов | JS файлов | Оценка JS методов |
| --- | ---: | ---: | ---: | ---: |
| ID | 26 | 125 | 4 | 14 |
| ACL | 6 | 21 | 0 | 0 |
| EV | 9 | 57 | 2 | 7 |
| TR | 7 | 26 | 0 | 0 |
| RENT | 19 | 104 | 9 | 34 |
| FIN | 10 | 46 | 0 | 0 |
| ACQ | 7 | 39 | 0 | 0 |
| PRO | 6 | 26 | 2 | 6 |
| TEAM | 9 | 30 | 0 | 0 |
| PLAY | 4 | 25 | 0 | 0 |
| VEN | 11 | 60 | 2 | 7 |
| TG | 10 | 66 | 0 | 0 |
| MSG | 6 | 31 | 3 | 21 |
| COM | 6 | 29 | 0 | 0 |
| CMS | 12 | 46 | 2 | 17 |
| SYS | 12 | 46 | 3 | 14 |
| Всего | 160 | 777 | 27 | 120 |

485 явно указанных PHP методов, 77 целых PHP suites. Часть изменённых whole files пересчитана по последним исходникам/журналу, остальные — по исторической инвентаризации, поэтому цифра ориентировочная. Не подменять реальные результаты --list-tests и не интерпретировать уменьшение candidate как удаление тестов. Все исключённые сценарии по-прежнему в полном suite. Особо не считать доказанными все matrix branches, mobile lifecycle, concurrency, внешние интеграции и PII; после запуска требуется gap review по risk IDs и явное решение по удалению. CI не менялся.

### Ограничение запуска кандидата

В v2 строка общего PHP filter около 43 КБ; PCRE может превысить лимит компилированного шаблона. Runner теперь разделяет классы на непересекающиеся пакеты с фильтром ≤12 КБ, проверяет компиляцию и возвращает nonzero при отказе любого пакета. `--all` собирает результаты всех PHP пакетов и Node. Повторный discovery/bootstrap — временная стоимость candidate validation; не считать время этого runner финальным временем CI. Не изменять штатный PHPUnit config до принятия контура.

## D22 — статическая и локальная проверка механизма отбора

- По сравнению с историческим dev d01f8975 перечитаны все 33 изменённые PHP-файла, включённые в кандидат. Все явно выбранные методы в этих файлах существуют. Шесть изменённых JS suites пересчитаны по исходнику. Для остальных файлов использована историческая инвентаризация + overlay, не runtime discovery.
- Уточнённая статическая оценка: 777 PHP + 118 Node = 895 объявленных проверок. Data sets и пять PostgreSQL scripts не включены в этот счёт как runtime cases. Исторический 3767 — приблизительная база другого среза.
- Локально PHP 8.4.24: синтаксис runner корректен; на синтетической fixture из 160 классов проверены четыре пакета, 563 ожидаемых имени включая data set, 83 исключённых имени не совпали. При искусственном отказе первого пакета запустились остальные PHP пакеты и реальный синтетический Node test, итоговый код 7 сохранился. Это тест механизма отбора, не тест Laravel/MSKBA и не фактический --list-tests приложения.
- Полный контур CI не изменён этим этапом, штатные проверки и PostgreSQL не отключены. Нужен запуск на checkout проекта с зависимостями и risk-gap reconciliation до перехода на новый gate. Не считать 895 окончательным достаточным набором и не удалять непроверенное покрытие автоматически.

## D23 — mandatory gap repair and actual isolated candidate validation

Added 37 explicit risk checks after reading current tests: mobile token registration/confirmation/settings boundaries, directed-trust rollback/tombstones, allow-list validation, staging bot isolation and circuit breaker, staff permission revision/rollback, tariff/occupancy and direct rental mode boundaries. Candidate v3 static estimate 814 PHP + 118 Node = 932; not a new release gate or runtime measurement. Important ID-31 legacy consent import and real PostgreSQL concurrency remain open, not claimed covered. Existing full CI and its PG workflow are unchanged. Added branch-only `.github/workflows/business-core-candidate.yml` to install dependencies, build frontend, discover actual full and candidate PHP cases and execute candidate PHP/JS on a GitHub runner. No deployment, environments or secrets; remove this temporary workflow before integration. Actual workflow status/results must be fetched and verified separately. This package deliberately repairs important coverage before further reduction.
