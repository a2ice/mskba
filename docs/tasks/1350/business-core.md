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
