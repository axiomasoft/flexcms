# Как проверить планы PostgreSQL для публичной страницы

При попадании в файловый кеш HTML платформа всё равно проверяет привязку хоста и текущий выпуск. Чтобы понять стоимость этих двух чтений, снимите их планы на том же опубликованном сайте, что и HTTP-метрики.

## Запуск

Из корня репозитория запустите [HTTP-измеритель](../../tools/performance/public_http.py). На хосте нужны Python 3 и Nginx. [Скрипт QA](../../scripts/run-qa.sh) использует тестовую топологию PostgreSQL 17 и запускает PHP в контейнере. Для сравнения ревизий используйте чистые рабочие деревья. Поле `sha` содержит Git HEAD и не учитывает локальные правки.

```sh
mkdir -p build
scripts/run-qa.sh http --samples 5 --postgres > build/http-postgres.json
```

Если используете отдельный worktree с уже запущенной тестовой топологией основного клона, задайте его имя проекта Compose перед командой, например `COMPOSE_PROJECT_NAME=flexcms`. Дождитесь окончания других тестов с PostgreSQL.

Проверьте код выхода и поля `correct`, `sql_budget_met`, `postgres.correct`. Все три значения должны быть `true`. При наличии `jq` получить сводку можно так.

```sh
jq -e '.correct and .sql_budget_met and .postgres.correct
  and (.sha == .postgres.sha) and (.after_worker.digest == .postgres.digest)' build/http-postgres.json
jq '.postgres | {sha, settings, tables, plans: (.plans | map_values({
  rows: .Plan["Actual Rows"], loops: .Plan["Actual Loops"],
  hit: .Plan["Shared Hit Blocks"], read: .Plan["Shared Read Blocks"],
  planning_ms: .["Planning Time"], execution_ms: .["Execution Time"],
  indexes: [.. | objects | .["Index Name"]? // empty]
}))}' build/http-postgres.json
```

## Что именно измеряется

[Фикстура публикации](../../tests/Feature/Core/AssembledOutboxDeliveryTest.php) применяет настоящие миграции, публикует выпуск № 1 и дожидается прогрева кеша через outbox. Приложение использует уникальную схему `assembled_probe_*`. После измерения HTTP [вход FastCGI для QA](../../tools/performance/request.php) обрабатывает один дополнительный `GET /welcome` через закрытый сокет. Этот запрос не входит в расчёт процентилей и пропускной способности.

[PostgresProbe](../../tools/performance/postgres.php) получает SQL и значения параметров из двух событий Laravel `QueryExecuted`. В отдельной транзакции `REPEATABLE READ, READ ONLY` на том же соединении инструмент проверяет схему и версию PostgreSQL и выполняет `EXPLAIN (ANALYZE, BUFFERS, SETTINGS, FORMAT JSON)` для каждого запроса. Затем повторяет выборки для проверки их значений и собирает размеры таблиц. Набор переданных операторов определяется самим кодом приложения. Заголовок диагностического запроса содержит только SHA.

| Поле | Исходный запрос | Что проверяется |
| --- | --- | --- |
| `postgres.plans.binding` | [ResolveSite::resolve](../../packages/site/src/Http/ResolveSite.php), таблицы `site_bindings` и `site_sites` | Активная привязка для `main.example.test` ведёт на тот сайт, для которого читается выпуск. |
| `postgres.plans.head` | [ReleaseRows::head](../../packages/publication/src/Internal/ReleaseRows.php), таблицы `pub_release_heads` и `pub_releases` | В рамках той же установки найден выпуск № 1 с 64-значным хешем манифеста. |

Ожидается HTTP 200, контрольный текст страницы, тот же SHA-256 HTML, что в первом запросе серии, и по одной строке за одно выполнение корня каждого плана. При изменении состава запросов проверьте реальный путь чтения и бюджет SQL. Сбор планов требует двух чтений даже в режиме `--observe`.

## Как читать результаты

- В `postgres.plans.*.Plan` проследите узлы `Plans` до сканирования таблиц. Сравните `Plan Rows` и `Actual Rows` с учётом `Actual Loops`. Найдите фактически использованные `Index Name` и условия отбора. Полный список доступных индексов находится в `postgres.tables.<таблица>.indexes` вместе с их определениями.
- `Shared Hit Blocks` показывает обращения к блокам в общих буферах. `Shared Read Blocks` учитывает чтение в эти буферы, которое мог обслужить кеш ОС. Счётчики родителя уже включают работу дочерних узлов. Не складывайте их по всему дереву.
- В `postgres.tables` поле `rows` получено через `count(*)`. `table_bytes` учитывает TOAST, `indexes_bytes` суммирует индексы, `total_bytes` объединяет обе величины. Поле `indexes[].bytes` показывает размер основного файла отдельного индекса. Определения и имена схем относятся к одноразовой фикстуре.
- В `postgres.settings` сравните версию сервера, размер блока, память и параметры планировщика. Вложенное `Settings` в плане перечисляет влияющие на планирование отклонения от настроек по умолчанию.

Сценарий с одной опубликованной страницей проверяет путь чтения на малом наборе. Одиночное повторное выполнение с инструментированием и уже прогретыми буферами нельзя считать p95 SQL или основанием для добавления индекса. Для вывода о масштабировании нужны данные целевого объёма и распределения. Подробнее в документации PostgreSQL 17 о [чтении планов](https://www.postgresql.org/docs/17/using-explain.html) и [размерах объектов](https://www.postgresql.org/docs/17/functions-admin.html).
