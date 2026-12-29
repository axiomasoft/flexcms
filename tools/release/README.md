# T01 · P1

Из корня flexcms, на Linux x86-64 с Python 3, Git, доступом к репозиториям axiomasoft и Docker. Выходные каталоги должны быть новыми. Проверки работают без монтирования соседей.

```sh
sh tools/release/build.sh /tmp/t01-a
sh tools/release/build.sh /tmp/t01-b
python3 tools/release/compare.py /tmp/t01-a/profiles /tmp/t01-b/profiles
sh tools/release/check.sh /tmp/t01-a
```

Процесс фиксирует PHP CLI и FPM 8.5.13, Composer 2.11.4, Node 24.24.0 и pnpm 11.10.0. В контейнере `/repo` и `/dist` доступны только для чтения. Корень `/app` и кэш Composer отдельные для каждого запуска. В тестовом корне после boot выполняется `vendor/bin/phpunit --filter ProfileCompositionTest`. Короткий вызов примера в этом же процессе оболочки после экспорта PROFILE и PROFILE_PLAN_SHA256 — `php /repo/tools/release/module.php`. Пример studio/pickup 1.0.0 проверяет компиляцию, право, кнопку и чтение в изолированном тесте. В поставку он не включён.

В R2 `check.sh` начинает со Store. В каждом тестовом контейнере `/store-cache` доступен только для чтения и указывает на `test-store/bootstrap/cache`. Для прямого запуска PHPUnit нужен тот же каталог с прогретым `config.php`. Проба меняет копию конфигурации в отдельном процессе. Проверки дерева изменяют только одноразовую копию зависимостей с тома, подключённого для чтения. Повторный `boot.sh` очищает локальный `bootstrap/cache/config.php` до холодной пробы.

В отчётах cold и warm поле `configKeys` содержит отсортированные имена верхнего уровня без значений. InspectBoot проверяет обязательные ключи хоста и точный список торговых ключей. В origins и производном SBOM поле `sha1` связывает архив с Composer `dist.shasum`. Идентификатором архива остаётся SHA-256. После обновления формата нужен новый каталог dist. После прерывания fetch можно повторить `dist.py` с теми же каталогами.

## Источники и обновления

- `config/platform/workspace.json` задаёт издателя, ревизию, систему и вложенные пакеты. У Tenant и Chatom нет активных пакетов. Themeon поставляет исходный workspace Themeply. В ресурс попадает CSS с именем по хешу. Исходная версия 0.0.0 остаётся внутри сборщика. У студии собственный вариант темы и symfony/yaml.
- Версии с номером патча 20261215 — внутренние снимки на основе исходных ограничений. Это номера репозитория сборщика. Они не обозначают теги upstream. Пакеты используют неизменённые манифесты с исходными лицензиями. Внешние библиотеки берутся из Packagist по lock. Установка отключает plugins и scripts. Известные взаимные зависимости Filament 5.12.6 и Flysystem Local 3.35.3 указаны явно в ReadWorkspace. Для модулей дополнительно работает компилятор Packman.
- Для обновления выделить новый номер, проверить HEAD издателя и лицензии. В новом каталоге выполнить `python3 tools/release/dist.py SRC DIST`, сверить origins.json и SHA-256 packages.json с реестром, отдельно разрешить корни через Composer update в изолированной среде с DIST на /dist. Обновить карту провайдеров, ограничения, lock и их хеши совместно с проверками холодного запуска и повторной сборкой. Отдельно проверить изменения регистрации и привязок.
- Для изъятия указать SHA-256 архива в массиве `/dist/withdrawn.json` в рабочей копии каталога выбора. Перепроверить `php /repo/tools/release/preflight.php`. Сохранённые каталоги `editions/<edition>/<tree>/` не переиспользуются. Восстановление состава проверяется compare.py по двум независимым копиям. Доступны граф, реестр лицензий, инвентаризация файлов, SBOM, план, отчёты загрузки, lock и архив. Кэш конфигурации включён в сравнение. Из дерева исключены только отчёты, storage и тестовый стенд.

## Пределы стенда

Архив P1 предназначен для испытаний при APP_ENV=testing с базовым путём /app. Он не подписан и не предназначен для промышленного развёртывания. Для проверки плана передать доверенный SHA-256 файла bootstrap/plan.json в PROFILE_PLAN_SHA256 и имя корня в PROFILE. Запускать CLI-пробы в разных процессах. Политики и разрешение в module.php живут только в процессе примера.

Для диагностики создать изолированную Docker-сеть без опубликованных портов и независимые временные PostgreSQL 17.12 t01-cms, t01-store, t01-control с БД cms, store, t01_control. В отдельной установке до прогрева задать DB_CONNECTION=pgsql, DB_USERNAME=postgres, DB_HOST=t01-<profile>, DB_DATABASE=<profile>. Подключить контейнер к сети. Сбросить кэш конфигурации при изменении окружения. Для одноразовой БД выполнить последовательно следующие команды.

```sh
php /repo/tools/release/pg.php
php /repo/tools/release/pg.php
php /repo/tools/release/pg.php migrate:rollback
php /repo/tools/release/pg.php
```

Проба ограничена журналом Packman Modules и миграциями установленных пакетов Commerz. Проверка полного плана DDL относится к отдельному исполнителю. Для CMS запустить `php /repo/tools/release/denied.php`. Проверяется привязка учётной записи в отдельном кластере и отсутствие записи при двух вызовах enable без удостоверения физического владельца. Три решения самого gate проверяются в module.php.

Для Store выполнить `php /repo/tools/release/p6.php` на пустой схеме после миграций. Ожидаемый диагностический код 6 означает два воспроизведённых отказа ShippingAddressRequired после котировки физического товара. Данные откатываются транзакцией. Отдельный контроль full не входит в профиль. Приёмка J6, конкуренция и повтор заказа остаются у T04. Версионный вход T02 и T05 — plan.json и два lock, T04 — минимальный Store и проба P6, T08 — assets.json и архив. Реальные прогоны этих потребителей отложены.


## Подписанный тестовый выпуск текущего хоста

Из корня чистого worktree вызвать сборку отдельно для `cms` и `store` под общей блокировкой стенда. Нужны абсолютные пути к принятому vendor соответствующего профиля, dist, дереву Themeply с готовым `packages/css/dist` и новому выходному каталогу.

```sh
flock -x "$W2_STATE/stand.lock" bash tools/release/build-current.sh "$PROFILE" "$VENDOR" "$DIST" "$THEME" "$OUTPUT"
```

Сборка читает исходники через `git archive HEAD`. Composer исключает dev-пакеты из рабочей копии без сети. После проверки обоих планов схем, холодного и тёплого запуска сборщик подписывает `application.zip` тестовым ключом `BuildSetup.php --fixture-trust`. Для каждого профиля передать ZIP, конверт `manifest.json`, `plan.json` и `application.zip.sha256`. Выпуск `b1` предназначен только для локального testMode.

Для CurrentArchiveTest подключить результат одного профиля в `/release:ro`, передать полный `CANDIDATE_SHA` и запустить тест из штатного тестового корня профиля. Для повторной проверки без checkout можно указать пустой каталог `T27_REPLAY_DIR`. Тест оставит там повторно проверенное дерево `private/staging/offline/tree`. Кеши Laravel размещать вне дерева выпуска. Доверенный PROFILE_PLAN_SHA256 берётся из packageSetDigest проверенного конверта.
# Local theme tokens (T30)

`themes/agency/tokens.json` and `themes/showcase/tokens.json` are portable local
palettes. Child values override the single parent's values. The generated
`theme.json` keeps the existing compiler contract; `CompileBlocks` remains the
only publisher of immutable CSS and release manifests. The supplier pin in
`config/platform/theme.json` is unchanged.

From the selected profile's `/app`, with vendor mounted read only:

```sh
php -d memory_limit=512M -d display_errors=stderr /repo/tools/release/build-theme-tokens.php --source-root=/repo --write
php -d memory_limit=512M -d display_errors=stderr /repo/tools/release/build-theme-tokens.php --source-root=/repo
```

Run build commands under the W2 shared `stand.lock`. Authoring with `--write`
requires a writable theme source checkout; verification and release compilation
use read only sources. `compile-blocks.php` rejects stale generated palettes
before publishing. The token command validates all inputs before writing; it
does not publish a release. Theme inputs accept opaque six digit RGB colours,
reject symlinks and preserve the existing one parent depth restriction.

Theme IDs for T38: `agency`, `showcase` (parent `agency`). Pickup variants:
`default`, `compact`; exact supplier `compact` precedes any `default` fallback.
The public document owns the common CSS scope on `<body data-site>`, including
exact supplier variants. Agency's default override, inherited by showcase,
supplies a native sequential focus target. It uses Themeply's pinned
`:focus-visible` rule with the local focus token. Locales belong to presentation
data; theme selection and CSS do not depend on locale or JavaScript.

Keep previous release caches, compiled views, source templates and asset
directories together. Roll back by loading the previous verified registry;
never regenerate old CSS from a changed palette. Public paths contain both
release ID and CSS digest. No schema, pricing, publication authority, C3
`deltaDigest`, ports or dependencies change.

## Локальная пара T43

В чистом worktree кандидата T43 укажите два принятых каталога vendor, dist T25,
дистрибутив Themeply и новый абсолютный путь вне Git. Команда запускает сборщик
T27 без сети. Для общего прогона держите один flock до конца teardown.

```sh
flock -x "$W2_STATE/stand.lock" bash tools/release/build-pair.sh "$CMS_VENDOR" "$STORE_VENDOR" "$DIST" "$THEME" "$PAIR"
```

В `cms/` и `store/` лежат выпуски b1 из HEAD. В `previous/` лежат b0 из
первого родителя HEAD. Оба исходных SHA записаны в соответствующие `product.sha`.
Сборка прервётся при расхождении профилей с T25 или занятом выходном пути.
Файлы `control.json` и `pgsql.json` содержат планы для корня /build.
Сверяйте `deltaDigest` в выбранном профиле внутри `config/platform/schema-map.json`
из ZIP, включая набор Storefront в Store. Сохраняйте каждый выпуск целиком.

Для ReleasePairTest в штатном /app задайте PROFILE, PROFILE_PLAN_SHA256,
CANDIDATE_SHA и BASE_SHA по этим двум файлам. Подключите только свои каталоги
b1 и b0 в /release и /previous для чтения. Нужны пустые одноразовые PG17
`t43-pgsql/test_pgsql` и `t43-control/test_control` с отдельными T09_APP_CLUSTER
и T09_CONTROL_CLUSTER. Задайте подключения через DB_* и DB_CONTROL_*,
FLEXCMS_DISPOSABLE_TEST_DB=1, FLEXCMS_DISPOSABLE_DB_MARKER=test_ и
FLEXCMS_DISPOSABLE_DBS=test_pgsql,test_control. Проверка применяет
схемы, возвращает код под барьером в закрытом CLI-стенде и сохраняет
`reports/compatibility.json`. Для studio подключите только его тестовый vendor,
без архивов. На всех трёх профилях задайте T43_LOCAL_ONLY=1 перед boot.sh.

T44–T46 используют сохранённую пару из handoff T43. До распаковки сверяйте
`release.product`, SHA-256 обоих ZIP и подписи конвертов. Не пересобирайте
кандидаты, не обновляйте зависимости. Запускайте готовые работы раздельно,
при конфликте сверяйте входы и владельца записи. Перед R1 сопоставьте каждый
действующий критерий S P N X B I с полученными подтверждениями и отметьте
пробелы до передачи.
