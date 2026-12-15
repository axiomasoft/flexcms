# Рецензия на границы ядра и хоста

AGY Gemini 4 Neon XHigh · 15.12.2026 · `0adf6696-d6b4-4bee-b39d-06aa61c242dc` · [Контекст и решения](../integration-checks.md). Далее дословный ответ рецензента на переданную редакцию.

---

**Вердикт: Нужны исправления.**

Каркас 0.1 хорошо опирается на реальные точки CoreX, Packman и AzGuard, но до старта T01–T03 стоит снять 5 противоречий, бьющих по реальным методам. Анализ основан только на приложенных текстах; не приложенные файлы (`neon/scope.md`, `integration-checks.md`, исходники) не проверялись, согласование с альтернативами оценено лишь по отражённым здесь границам.

### Реальные противоречия плана

1. **Auto-discovery Laravel vs порядок `ProfileServiceProvider`** (`specs/modules/boot.md`, `corex.md`, `corex-scope.md`). `boot.md` оставляет `extra.laravel.providers` в пакетах и одновременно требует, чтобы `ProfileServiceProvider::register()` задал `corex.*` до resolve и регистрировал провайдеры по `ProfileBootPlan`. В Laravel `PackageManifest` регистрирует пакеты до `App\Providers\*`.
   *Риск:* `CoreOptions`, `PackmanRegistrar` и `MediaBindingsRegistrar` выполнятся раньше настроек хоста в случайном порядке.
   *Правка:* задать `extra.laravel.dont-discover: ["*"]` в корневых `composer.json` CMS и Store; использовать `extra.laravel.providers` только в `CompileProfile`/`InspectBoot`, а `corex.*` задавать в конфиге до регистрации.

2. **Ребро `Ext --> Publication`** (`product-launch/wave1/specs/ownership.md` vs `specs/modules/README.md`, `specs/access/README.md`). Граф `ownership.md` связывает `Ext --> Publication`, хотя `modules/README.md` разводит их через координатор хоста, а `access/README.md` запрещает `extensions.disable` публиковать.
   *Риск:* смешение прав администратора и выпускающего, лишняя зависимость `packages/extensions`.
   *Правка:* убрать это ребро из `ownership.md`, оставив оркестрацию в корне.

3. **Путь гостя vs `SitePrincipalAuthority` и `DataScope`** (`specs/modules/corex-scope.md` vs `specs/access/README.md`). Диаграмма `corex-scope.md` ведёт посетителя через `forCurrentPrincipal`/`run`, хотя `ScopeIdentity::principal` не имеет guest, а `SitePrincipalAuthority` разрешает `service` лишь с внутренних входов. Текст допускает путь без `DataScope`, но `access/README.md` задаёт только `SiteExecution::run` поверх `WorkScopeRunner`.
   *Риск:* сбой или системный `service` для HTTP-гостя, либо пропуск проверки `control`/эпохи на публичных чтениях.
   *Правка:* привести диаграмму к тексту, ввести `PublicExecution` (маршрут, маркер, open-режим) либо read-only `service`-канал с запретом пути сотрудника; в T03/T10 проверить требования `CoreX Media` к `CurrentWorkScope`.

4. **«Штатные aliases» `ScopedFieldPolicy` и составной PK `sit_users`** (`corex-scope.md`, `corex.md`, `access/README.md`). Сайты `s1`/`s2` делят `AccountRef`/`DataScope`, а `ScopedFieldPolicy` вызывает `find(id)` без `S` и не поддерживает составной PK. «Сохранять штатные aliases» оставляет прямым вызовам `DataScopeAuthorizer`/`FieldUsePolicy` путь без `S`, а составной PK `sit_users` ломает стандартный `EloquentUserProvider`/Filament.
   *Риск:* межсайтовая утечка и сбой auth-резолва `SiteUser`.
   *Правка:* обернуть оба контракта fail-closed site-декоратором (или тестом запретить прямой вызов); для `sit_users` закрепить UUID PK с уникальностью `(installation_id, subject_id)` либо кастомный `UserProvider` вне `ScopedFieldPolicy`.

5. **Неучтённый маркер `control`-кластера** (`corex-scope.md` vs `specs/ddl/control.md`, `ownership.md`). `IndependentControlStore` читает подготовленный маркер на `control`, но `ddl/control.md` и `ownership.md` допускают там лишь 3 таблицы `ScopeControlSchema` и `migrations`.
   *Риск:* ложный провал сверки каталога T02/P4.
   *Правка:* явно закрепить маркер (или нетабличный механизм) за `Delivery` в `ddl/control.md` и `ownership.md`.

### Штатные открытые опыты и выбор владельца

Не блокеры: пробы P1/P4/P5 (`corex/packages/panels`, `DefaultFilamentSurfaceGate`, разведение platform/module DDL и активации, сверка 88 миграций и динамических имён AzGuard/Vaulter/Departments, цена двух PG17-кластеров, upstream-запросы) и решение держать мост в `app/` без общей библиотеки.

### 3 сильные проверки для сохранения

1. Четыре состояния модуля, физическое удаление `Store` из CMS и падение теста на прямой DB-доступ к чужой таблице (`boot.md`, `modules/README.md`).
2. Красный тест без `PhysicalBindingVerifier` и негативные пробы J8: подмена `control`/`app`, повтор 64-hex `restoreEpoch`, старый `StoredWorkProof`, разделение `Commerz outbox` и `CoreX tickets` (`corex-scope.md`, `ddl/control.md`).
3. Изоляция пары сайтов с общими slug/логином/файлом: равенство PK из `ScopeResolver` и `canOnRecord` до `count`, fail-closed на неизвестный mapping в Filament и повторная `Authorize` при мутации (`access/README.md`, `boot.md`).
