# Вклад AGY Neon · Область, роли и авторизация

Первичный авторский вариант для разбора, 15.12.2026 · AGY Gemini 4 Neon XHigh · `c42eeb45-f387-4e88-9bbb-6cc5e821ec7d`. Здесь сохранены альтернативы имён, классов и псевдокод соавтора. Решения по их применению, снятые дубли и ограничения находятся в [сверке](../integration-checks.md). **Для реализации использовать [согласованный каталог](../../../specs/modules/README.md)**. Листинги ниже не проверялись исполнением.

---

Ниже — архитектурный вклад в детальный план реализации **C2 (Область, роли и запреты)** для **W1** на базе фактического среза `corex/packages/core` и `corex/packages/access`.

Ключевой принцип границы: **не переносить логику сайтов, гостя, витрины, лицензий C8–C9, C4-отката блоков и Filament в `corex/packages/core`**. CoreX отвечает за физическую изоляцию (`DataScope v3`, `ScopeAuthority`, `WorkScopeRunner`, `StoredWorkRunner`, `WorkQueueBoundary`) и базовый контур RBAC/AzGuard для аутентифицированных субъектов (`AccessChecker`, `ScopeResolver`, `DataScopeAuthorizer`). Вся семантика `siteId`, `sit_domains`, `Viewer` (включая гостя), единой точки решения, полей витрины и моста Filament живёт в хосте **FlexCMS Sites** (`FlexCMS\Sites\*`).

---

## 1. Инвентаризация существующих API и разрывы для W1

### 1.1. Фактически существующие классы и контракты (по приведённому срезу)

| Модуль / Класс или интерфейс | Фактические методы / свойства из среза | Жизненный цикл (DI) | Реальная роль и ограничения для W1 |
|---|---|---|---|
| `CoreX\Context\Laravel\ContextRegistrar` | `register(Application $app): void`, `boot(Application $app): void` | Registrar | Подключает `ScopedSyncConnector` для `sync`-очереди, хук `Queue::createPayloadUsing` → `WorkQueueBoundary::stamp`, события `JobProcessing` → `processing`, `JobAttempted` → `finished`, `WorkerErrorOccurred` → `forgetScopedInstances`, транзакционные слушатели `LocalWorkTransactions`. |
| `CoreX\Config\Data\CoreOptions` | Поля, видимые в регистраторах: `tenantContextResolver`, `tenancyManager`, `impersonationService`, `dataScopeAuthorizer` | Singleton | Точка конфигурации хостом реализаций SPI через `ConfiguredImplementation::resolve(...)`. **Ограничение:** `dataScopeAuthorizer` перекрывается ниже в `AccessBindingsRegistrar`. |
| `CoreX\Context\Contracts\TenantContextResolver` | `current(): TenantContext` | **Singleton** | Резолвит boxed/tenant-контекст (`TenantContext(account: AccountRef, workspace: ?WorkspaceRef, boxed: bool)`). По умолчанию — `SingleAccountResolver` (константный UUID `00000000-0000-7000-8000-000000000000`, `slug: 'boxed'`, `workspace: null`, `boxed: true`), который **запрещено** использовать для различения установок. |
| `CoreX\Context\Contracts\WorkScopeDirectory` | `account(string $accountId): AccountRef`, `workspace(string $workspaceId): WorkspaceRef` | Scoped (`BoxedWorkScopeDirectory`) | Справочник аккаунта/workspace для `VerifiedWorkScope`. |
| `CoreX\Context\Contracts\ScopeAuthority` | `resolve(AccountRef $account): PhysicalBinding` | Scoped (`DatabaseScopeControl`) | Возвращает физическую привязку (`PhysicalBinding`) для аккаунта (источник актуальной `restoreEpoch` и `bindingGeneration`). |
| `CoreX\Context\Contracts\AccountConnectionResolver` | `resolve(AccountRef $account): DatabaseConnectionConfig` | SPI | Определяет верифицированную конфигурацию БД аккаунта без переключения/открытия соединения. |
| `CoreX\Context\Contracts\DataScopeFactory` | `forCurrentPrincipal(TenantContext $context): DataScope` | Scoped (`VerifiedWorkScope`) | Строит `DataScope v3` для текущего аутентифицированного субъекта. **Не содержит `siteId` и не рассчитан на гостя.** |
| `CoreX\Context\Contracts\WorkScopeRunner` | `run(DataScope $scope, Closure $work): mixed` | Scoped (`VerifiedWorkScope`) | Запускает работу в проверенной физической области `DataScope`. |
| `CoreX\Context\Contracts\StoredWorkRunner` | `runStored(DataScope $scope, StoredWorkProof $proof, Closure $work, ?OperationKey $attempt = null): mixed` | Scoped (`VerifiedWorkScope`) | Исполнение отложенной/прочной работы по конверту брокера или durable-строке владельца. |
| `CoreX\Context\Contracts\CurrentWorkScope` | `assert(DataScope $scope, ?ConnectionInterface $connection = null): TenantContext` | Scoped (`VerifiedWorkScope`) | Утверждает соответствие текущей физической области и подключения переданному `DataScope`. |
| `CoreX\Context\Contracts\Principal` | `principalType(): PrincipalType`, `principalId(): string` | SPI | Единый контракт аутентифицированного субъекта (пользователь, агент, API-ключ). |
| `CoreX\Data\Data\ScopeIdentity` | `opaque(string $value): void`, `principal(string $kind, string $id): void`, `physical(string $deployment, string $binding, int $generation, string $incarnation, string $epoch): void` | Value/Validator | **Критично:** `principal()` принимает **только** `['user', 'agent', 'api_key', 'service']`; `'guest'`/`'visitor'` запрещены. `opaque()` — непустая строка до 128 байт без управляющих символов `\x00-\x1f\x7f`. `epoch` — строго 64 hex-символа `[a-f0-9]`, `generation >= 1`. |
| `CoreX\Data\Data\DataScope` | `VERSION = 3`; `deploymentId`, `accountId`, `workspaceId`, `bindingId`, `bindingGeneration`, `accountIncarnation`, `restoreEpoch`, `principalKind`, `principalId` (`implements DurablePayload`) | Readonly DTO | Физический и субъектный конверт v3. Сериализуется через `DataScopeCodec` (`ArrayDataScopeCodec`). **Поля `siteId` нет и быть не должно.** |
| `CoreX\Data\Contracts\DataScopeAuthorizer` | `authorize(DataScope $scope, RecordRef $record, FieldSelection $fields, FieldUse $use): DataScopeAccessDecision` | Scoped | Проверка допустимости набора полей для записи и режима использования (`FieldUse`). В `DataRegistrar` по умолчанию стоит `DenyDataScopeAuthorizer` для `FieldUsePolicy`, но `AccessBindingsRegistrar` **переопределяет** оба контракта на `ScopedFieldPolicy`. |
| `CoreX\Access\Laravel\AuthOptions` | `fromArray(array $config): self`; поля `panel`, `cacheStore`, `workspaceScopeClass`, `identityEnabled`, `identityConnection`, `identityTable`, `identityColumns`, `policyPanels` | Singleton | Конфигурация `corex-access`. `policyPanels` маршрутизирует `"{entityKey}.{action}"` в конкретную панель AzGuard. |
| `CoreX\Access\Laravel\PrincipalIdentity` | `fromPrincipal(Principal)`, `principalType()`, `principalId()`, `getMorphClass()`, `getAuthIdentifier*()`, `getAuthPassword*()`, `getRememberToken*()` | `final readonly` | Носитель аутентификации Laravel для `Principal`. **Не реализует интерфейсы Filament (`FilamentUser`, `HasName`) и объявлен `final`.** |
| `CoreX\Access\Identity\Laravel\PrincipalUserProvider` | `retrieveById`, `retrieveByToken` (`null`), `updateRememberToken` (no-op), `retrieveByCredentials`, `validateCredentials`, `rehashPasswordIfRequired` | Auth provider (`corex-principal`) | Всегда фильтрует живых пользователей (`active = true AND deleted_at IS NULL`). **Подводный камень:** `validateCredentials` и `rehashPasswordIfRequired` проверяют `$user instanceof PrincipalIdentity`. |
| `CoreX\Access\Contracts\AccessChecker` & `CoreX\Access\Laravel\ScopeResolver` | `allowed(Principal, string, string): bool`, `canOnRecord(Principal, string, object): bool`; `apply(Builder, Principal, string, string, ?RecordContext): Builder` | Scoped (`PanelAccessChecker`) | Базовая проверка прав и SQL-видимости через AzGuard. **Два ключевых факта из `PanelAccessChecker`:** (1) если `policyPanels` не задан для `entity.action`, а модель реализует `ProvidesAccessScope`, то `apply()` бросает `ExactVisibilityUnavailable(reason: 'resource_owner_adapter')`; (2) `decide()` берёт `$scope = $this->contexts->scope()` (контекст аккаунта/workspace, без `siteId`). |
| `CoreX\Access\Contracts\RoleMatrixCompiler` & `ScopeMapVersions` | `compile(string $roleId): void`, `recompileAll(): void`; `current(string $roleId): int` | Bind / Call SPI | Компиляция ролевой матрицы и версионирование карты областей по `roleId`. В `AccessIntegrationRegistrar` подписано обновление прав через `PermissionsMerger` на `ModuleEnabled`/`ModuleDisabled`. |

### 1.2. Что отсутствует в срезе и требует проверки в репозитории до начала кодинга

Чтобы не выдумывать существующие методы и поведение, перед стартом первого шага необходимо инспектировать следующие классы (их имена видны в регистраторах, но исходники не приведены):

| Класс / Контракт вне среза | Что именно проверить | Влияние на дизайн W1 |
|---|---|---|
| `CoreX\Context\Enums\PrincipalType` | Есть ли case `Service` (кроме `User`, `Agent`, `ApiKey`)? | Определяет, можно ли представлять хост-сервисную идентичность через `Principal` или только в `DataScope::$principalKind = 'service'`. |
| `CoreX\Context\Internal\BoxedWorkScopeDirectory` и `DatabaseScopeControl` | Читают ли `accountId` из `TenantContextResolver::current()` или жёстко привязаны к `SingleAccountResolver` / `ScopeOptions`? | Если жёстко привязаны к константе `SingleAccountResolver`, потребуется либо хост-биндинг `WorkScopeDirectory`, либо микроправка upstream. |
| `CoreX\Context\Internal\AuthenticatedWorkPrincipal` и `VerifiedWorkScope` | Как `forCurrentPrincipal`, `run`, `runStored` реагируют на `principalKind = 'service'` и на отсутствие Laravel `Auth::user()`? | Определяет, сможет ли гостевая C7-операция/очередь работать через `WorkScopeRunner`/`StoredWorkRunner` с `principalKind = 'service'` без правок core. |
| `CoreX\Context\Laravel\WorkQueueBoundary` и `StoredWorkOrigins` | Как `stamp($payload)` ведёт себя при dispatch из гостевого HTTP-запроса (без активного `VerifiedWorkScope`) и как сохраняет/проверяет `StoredWorkProof`? | Определяет точку сцепки `SiteJobPayload` с очередью CoreX. |
| `CoreX\Access\Access\Internal\ScopedFieldPolicy` и `CoreX\Access\Access\Internal\CoreXAccessContextMapper` | Какие именно поля/контекст проверяет `ScopedFieldPolicy` и как `CoreXAccessContextMapper::scope(?RecordContext)` формирует AzGuard-scope? | Определяет, как `SiteFieldPolicy` комбинирует результат CoreX с сайт-политикой полей и как работает `sites`-панель AzGuard. |
| `CoreX\Access\Access\Internal\EffectiveWorkspaceScope` и `WorkspaceScopeWiring` | Является ли `workspace_scope_class = null` безопасным no-op в boxed-режиме без workspace? | Гарантия отсутствия ложного глобального Eloquent-скоупа в W1. |
| `CoreX\Data\Contracts\FieldUsePolicy`, `DataScopeCodec`, `OperationHandler` | Точные сигнатуры методов `FieldUsePolicy`, `DataScopeCodec` и контракта `OperationHandler::handle`. | Точная типизация адаптеров на границе операций и сериализации. |

### 1.3. Чего не хватает для W1: Хост Sites vs Минимальный upstream

| Потребность W1 (из C2) | Статус в CoreX | Где закрываем |
|---|---|---|
| Уникальный `installationId` и boxed `accountId` (отказ от константы `SingleAccountResolver`) | Есть SPI `TenantContextResolver` + `CoreOptions::$tenantContextResolver` | **Хост Sites** (`BoxedInstallationTenantResolver`). *Upstream нужен только если `BoxedWorkScopeDirectory` не читает `TenantContextResolver`.* |
| `SiteScope` (`siteId`, `locale = 'ru'`, канонический домен, `sit_domains`, проверка алиаса, доверенный прокси) | Отсутствует (и не должно быть в core) | **Хост Sites** (`SiteScope`, `SiteDomainResolver`, `ResolveSiteHttpContextMiddleware`). |
| Привязка `storeId`, `sellerId`, `channel` к сайту и проверка у Commerz | Отсутствует в CoreX и CMS | **Хост Sites** (`StoreChannelBinding`, резолвер конфигурации Store/Commerz, снимок в заказе). |
| Субъект `Viewer` (посетитель, владелец гостевой корзины с устойчивым `subjectId`, сотрудник, задача) | В CoreX только аутентифицированный `Principal` | **Хост Sites** (`Viewer` + отдельная ветвь гостя в единой точке решения). |
| Представление гостевого/публичного чтения в `DataScope` без подстановки сотрудника | `ScopeIdentity::principal` допускает `'service'`, но не `'guest'` | **Хост Sites**: публичное чтение — в проекции хоста; при необходимости `DataScope` — ограниченная сервисная идентичность `'service'`. *Минимальный upstream — только если `VerifiedWorkScope` блокирует `'service'` без `Auth::user()`.* |
| Единая точка решения (реестр операции/канала → область → C8–C9 + приоритет повтора принятого заказа → права → видимость строк → поля → повторная проверка перед записью) | В CoreX разрозненные примитивы `AccessChecker`, `ScopeResolver`, `DataScopeAuthorizer` | **Хост Sites** (`SiteOperationExecutor` + `SiteDecisionGate` + `EntitlementActionGate` + `SiteFieldPolicy`). |
| Права на уровне конкретного `(siteId, packageId)` и разделение C9/C4 (`install`, `disable_display` с резервным видом, `publish`, отзыв внешнего права) | В CoreX матрица/активность сущности уровня аккаунта/модуля | **Хост Sites** (`SiteBlockPolicy`, таблица сайт-грантов и явных запретов + AzGuard-панель `'sites'` через `AuthOptions::$policyPanels`). |
| Работа Filament поверх `PrincipalIdentity` и выбор текущего сайта в панели | `PrincipalIdentity` — `final`, без `FilamentUser`/`HasName` | **Хост Sites** (`PanelPrincipalIdentity` + `SitesFilamentUserProvider` + `SitesPanelContextMiddleware`). |
| Перенос `SiteScope` и ссылки на действие в очередь, повторное решение в воркере, отзыв гостевых удостоверений после смены `restoreEpoch` | CoreX переносит и проверяет только `DataScope` (`WorkQueueBoundary`, `StoredWorkRunner`) | **Хост Sites** (`SiteJobPayload`, `SiteJobRunner`, привязка гостевых токенов и кэша к `restoreEpoch` из `ScopeAuthority`). |
| Обязательный явный `SiteScope` во всех методах репозиториев (запрет `findById($id)`) | Не относится к CoreX | **Хост Sites** (контракты репозиториев + статический/архитектурный тест запрета необластных методов). |
| Полная очистка контекста, request-кэшей и резолверов в `finally` (HTTP, CLI, Queue, переключение сайта) | CoreX чистит только `JobAttempted` и Octane `WorkerErrorOccurred` | **Хост Sites** (`SiteContextResetter` в `finally` на каждом входе). |

---

## 2. Как реально привязать `site` и гостя к CoreX boxed, access, полям, Filament и queue

### 2.1. CoreX Boxed, `installationId` и `SiteScope`

1. **Замена `SingleAccountResolver` на уровне конфигурации хоста:**
   - В `config('corex.*')` (`CoreOptions::$tenantContextResolver`) регистрируется `BoxedInstallationTenantResolver` (singleton).
   - Поскольку `TenantContextResolver` — **singleton**, он не хранит никакого per-request/per-site состояния. Он читает неизменяемую для данной установки запись `InstallationIdentity` (`installationId`, стабильный boxed `accountId`, `accountSlug`, `accountStatus`), созданную при первой активации и переживающую повтор установщика, обновление и штатное восстановление.
   - `TenantContext` всегда возвращается с `workspace: null`, `boxed: true`.
   - `AuthOptions::$workspaceScopeClass` в W1 оставляется `null` (не маскировать `siteId` под `workspace_scope_class`!).
2. **Жёсткое разделение `DataScope v3` и `SiteScope`:**
   - `DataScope v3` остаётся нетронутым контрактом CoreX: фиксирует физическое подключение (`deploymentId`, `bindingId`, `bindingGeneration`, `accountIncarnation`, `restoreEpoch`) и `accountId` + `principalKind`/`principalId`.
   - `SiteScope` живёт в FlexCMS Sites и содержит `installationId`, `accountId`, `siteId`, `locale` (в W1 фиксированно `'ru'`), `canonicalDomain`, `domainBindingId`.
   - `SiteScope` **всегда передаётся явно** в каждый метод чтения/записи доменных репозиториев и проекций. Контейнерный `SiteContextStore` (`scoped`) используется только на периметре (middleware, AzGuard-панель `'sites'`, привязка логов/аудита) и **не заменяет** явный параметр `SiteScope`.
3. **Входы (HTTP / PHP / CLI / Queue) и защита от подмены:**
   - **HTTP:** `TrustedDomainNormalizer` берёт хост только из доверенных параметров веб-сервера/доверенного прокси. До любого обращения к контенту `SiteDomainResolver` ищет активную привязку в `sit_domains`:
     - `0` активных записей → немедленный отказ (до контента);
     - `> 1` активных записей (спорная привязка) → немедленный fail-closed отказ;
     - активный алиас → проверка, что канонический домен активен и принадлежит тому же `(installationId, siteId)` → редирект на канонический домен без выдачи контента;
     - ровно одна активная каноническая привязка → сборка `SiteScope`.
   - **PHP / CLI / Queue:** `SiteWorkContextFactory` собирает тот же `SiteExecutionContext` по зарегистрированному источнику (`siteId` + `ScopeAuthority::resolve($account)` для актуальных `bindingGeneration` и `restoreEpoch`), проверяя активность сайта и актуальность полномочий.
   - **Запрет подмены из тела/запроса:** на границе `SiteOperationRequest` поля `account`, `account_id`, `seller`, `seller_id`, `role`, `roles`, `principal_id` из пользовательского ввода явно отклоняются (ошибка валидации/запрета, а не молчаливое принятие).

### 2.2. Гость (`Viewer`) и привязка к `ScopeIdentity`

Из `ScopeIdentity::principal()` следует жёсткий факт: допустимы только `user | agent | api_key | service`. Поэтому вводится **двухрежимная модель гостя без подстановки сотрудника**:

1. **Единая модель `Viewer` в хосте Sites (4 несмешиваемых варианта):**
   - `Visitor` (публичный посетитель без персональной корзины, `subjectId = null`);
   - `GuestCartOwner` (подтверждённый владелец гостевой корзины/квитанции с устойчивым криптографически/серверно проверенным `subjectId`, привязанным к `siteId` и текущей `restoreEpoch`);
   - `StaffPrincipal` (аутентифицированный сотрудник, оборачивающий CoreX `Principal`);
   - `SystemTask` (объявленная фоновая/планируемая задача с ограниченным списком разрешённых операций).
   - Ключ команды (idempotency/command key) и параметры URL **никогда** не порождают `Viewer` и не дают прав на чтение чужой корзины или квитанции.
2. **Публичное чтение витрины (Посетитель) — режим проекции хоста:**
   - Для публичного чтения страниц, опубликованных блоков, каталога, предложений и разрешённых вариантов изображений **не требуется** аутентифицированный `Principal` и не требуется вызывать `DataScopeFactory::forCurrentPrincipal()`.
   - Чтение выполняется через **host read projection** (`PublishedSiteReadProjection`) с явным `SiteScope`, жёстким фильтром `published` и белым списком опубликованных полей/вариантов медиа.
   - Запрос оригинала изображения, черновика или чужой карточки возвращает единый «не найдено / недоступно» без раскрытия факта существования объекта.
3. **Когда для гостевой/системной операции нужен `DataScope v3` (например, запись корзины/заказа C7, постановка прочной задачи, проверка физической привязки):**
   - Хост формирует `DataScope` с **собственной ограниченной сервисной идентичностью**:
     - `principalKind = 'service'`,
     - `principalId = 'sites.guest-runtime:' . $siteScope->siteId` (или `'sites.scheduler:' . $siteScope->siteId` для планировщика),
     - предварительно валидируемой через `ScopeIdentity::principal('service', $principalId)` (укладывается в лимит 128 байт, без управляющих символов).
   - **Страховочное правило C2:** если при проверке непредставленного `VerifiedWorkScope` выяснится, что CoreX не допускает запуск с `principalKind = 'service'` без `Auth::user()`, то для чтения витрины остаёмся строго в проекции хоста (п. 2), а в CoreX подаётся минимальный upstream-запрос на поддержку `service`-principal в `WorkScopeRunner`/`StoredWorkRunner` — **подстановка `principalKind = 'user'` (сотрудника) категорически запрещена**.
4. **Восстановление (`restoreEpoch`) и гостевые удостоверения:**
   - Сессионный/клиентский маркер владельца гостевой корзины и выданный доступ к квитанции привязываются к `(installationId, siteId, subjectId, restoreEpoch)` (актуальная `restoreEpoch` читается из `ScopeAuthority::resolve($accountRef)`).
   - После restore `restoreEpoch` меняется → старое удостоверение гостя автоматически отклоняется.
   - Для демонстрации после restore существует отдельная аудируемая операторская операция `sites.guest.reverify_demo_subject`, которая повторно удостоверяет того же субъекта по тестовой привязке при участии уполномоченного оператора. Если владение подтвердить нельзя — доступ третьей стороне не выдаётся, допускается только проверка уполномоченным оператором в его канале.

### 2.3. Access, видимость строк, поля и единая точка решения

#### Порядок проверок в единой точке решения (`SiteOperationExecutor::execute`)
Этот конвейер обязателен **для всех** вызовов: HTTP витрины, Filament-панели, очереди, CLI и внутренних межмодульных вызовов:

1. **Реестр операции и канала (`SiteOperationRegistry`):** допущена ли операция вообще и разрешена ли она для текущего канала (`public_http`, `filament_panel`, `queue_worker`, `cli_scheduler`, `internal`). Незарегистрированная операция → немедленный отказ.
2. **Контекст области и вид действия:** валидны ли `SiteScope`, `installationId`, (при наличии) `StoreChannelBinding` и `DataScope` (актуальность `restoreEpoch`/`bindingGeneration`). Запрещённые поля из тела запроса уже отклонены.
3. **Авторизованный повтор принятого заказа (приоритет до запрета новой продажи):** для операций C7 до проверки запрета *новой* продажи проверяется, является ли запрос авторизованным повтором уже принятого заказа этого же `Viewer` в том же `SiteScope` и `StoreChannelBinding`. Если да — разрешается идемпотентный возврат результата по неизменяемому снимку заказа (если субъект подтверждён).
4. **Статус модуля и лицензия (`EntitlementActionGate`, C8–C9):** активен ли модуль и позволяет ли лицензия конкретное действие (включая запрет новой продажи при истёкшей/ограниченной лицензии).
5. **Развилка субъекта (явный запрет решающий, по умолчанию — отказ):**
   - **Ветвь Гостя (`Visitor` / `GuestCartOwner`):** допускаются **только** операции, явно помеченные в реестре как публичное опубликованное чтение или личные операции C7. Для C7 обязательно подтверждение владения (`cart.owner_subject_id === $viewer->subjectId` и совпадение `siteId` и `restoreEpoch`). CoreX `AccessChecker` для гостя **не вызывается**.
   - **Ветвь Сотрудника (`StaffPrincipal`):**
     - Проверка базовой активности сущности и прав в CoreX: `AccessChecker::allowed($principal, $entityKey, $action)` (и при наличии объекта — `AccessChecker::canOnRecord($principal, $action, $record)`).
     - Проверка сайт-привязки, пер-сайтовых грантов/ролей и **явных запретов (`explicit deny`)** в `SitesGrantStore` (для C9/C4 дополнительно по паре `(siteId, packageId)` — роль администратора сама по себе не даёт права!).
     - Проверка специфических запретов ролей C2 (например: Редактор не имеет кода/публикации/заказов; Оператор магазина не меняет лицензию, исходную сумму и чужую область; Администратор установленного продукта не выбирает произвольный источник пакета, не публикует черновики, не меняет размещения и не включает показ обратно автоматически).
   - **Ветвь Задачи (`SystemTask`):** операция должна быть явно объявлена как допустимая для планировщика/воркера, а права и `restoreEpoch` перепроверяются заново в момент исполнения.
6. **Видимость строк ДО выборки:**
   - Каждый запрос репозитория начинается с обязательного явного условия `site_id = $siteScope->siteId` (и `installation_id`, где применимо).
   - Для сотрудника дополнительно применяется `ScopeResolver::apply($query, $principal, $entityKey, $action, $recordContext)`.
   - **Важный нюанс `PanelAccessChecker`:**
     - Все сайт-изолированные сущности, зарегистрированные в CoreX `EntityRegistry`, должны быть прописаны в `config('corex-access.policy_panels')` с владельцем `'sites'` (AzGuard-панель хоста).
     - Почему это критично: в `PanelAccessChecker::apply()` любая модель с `ProvidesAccessScope` без записи в `policy_panels` преднамеренно бросает `ExactVisibilityUnavailable(reason: 'resource_owner_adapter')`, а в `decide()` сравнивает `$record->azguardScope()` с аккаунт-скоупом `CoreXAccessContextMapper::scope()`. Подключение панели `'sites'` через `policy_panels` переводит и `decide()`, и `apply()` в сайт-осведомлённую логику хоста, а забытая запись в `policy_panels` безопасно срабатывает fail-closed!
7. **Перечень полей ДО отдачи результата (`SiteFieldPolicy`):**
   - **Почему нельзя положиться на один `DataScopeAuthorizer`:** `AccessBindingsRegistrar` безусловно алиасит `DataScopeAuthorizer` и `FieldUsePolicy` на `ScopedFieldPolicy`, а контракт `DataScopeAuthorizer::authorize(DataScope $scope, RecordRef $record, FieldSelection $fields, FieldUse $use)` не принимает `SiteScope` и не знает о госте.
   - **Решение в хосте (композиция без переписывания core):** `SiteFieldPolicy` принимает `(SiteExecutionContext, RecordRef, FieldSelection, FieldUse)`:
     - для **Гостя**: строгий белый список полей со статусом `public_published` (и разрешённых деривативов изображений; оригинал и служебные/черновые поля всегда отсекаются);
     - для **Сотрудника**: вызывает CoreX `DataScopeAuthorizer::authorize(...)` **и пересекает** результат с сайт-политикой полей (в частности, явный запрет полей с произвольным кодом/скриптами для роли Редактора и запрет редактирования исходных денежных полей заказа для Оператора). Любой явный запрет побеждает.
8. **Повторная проверка полномочий и версии непосредственно перед записью:**
   - Внутри транзакции записи заново проверяются: актуальность `SiteScope` и `DataScope`, права субъекта по **всем** затронутым документам и оптимистическая версия (`expectedVersion`).
   - Пример C2 (Выпускающий): если между просмотром превью и подтверждением публикации право утрачено хотя бы на одну страницу набора или изменилась её версия — вся транзакция публикации откатывается атомарно, переключение указателя публикации не происходит.

#### Разделение C9 и C4 в хосте (`SiteBlockPolicy`)
В политике хоста это **три независимых разрешения** (с проверкой конкретного `siteId` и `packageId`):
- `sites.block.install` (Администратор установленного продукта): установка только из утверждённого реестра пакетов + отчёт совместимости; запрет произвольного источника и запрет публикации черновиков/размещений.
- `sites.block.disable_display` (отдельное право Администратора установленного продукта для C4): единственная допустимая мутация — перевод уже опубликованных экземпляров блока на **резервный вид** (fallback) в данной области. Отзыв внешнего права (лицензии/подписки) принудительно выставляет ту же блокировку показа в этой области.
- `sites.page.publish` / `sites.placement.publish` (Выпускающий): добавление размещения или возврат показа блока после повторного включения пакета/лицензии требует явного подтверждения Выпускающего — автоматический возврат показа запрещён.

### 2.4. Права Filament (административная панель FlexCMS)

1. **Совмещение `final readonly PrincipalIdentity` с Filament (без правок `corex-access`):**
   - `PrincipalUserProvider` возвращает `PrincipalIdentity`, который объявлен `final`, не реализует `FilamentUser` и `HasName`, а `validateCredentials`/`rehashPasswordIfRequired` требуют `$user instanceof PrincipalIdentity`.
   - **Решение моста в хосте:**
     - `PanelPrincipalIdentity` реализует `Authenticatable`, `CoreX\Context\Contracts\Principal` и контракты Filament (`FilamentUser`, `HasName`), инкапсулируя внутри `PrincipalIdentity` и профиль отображения (`displayName`, `email`).
     - `PanelPrincipalIdentity::getMorphClass()` делегирует `$this->inner->getMorphClass()` (возвращает строковый тип принципала, не имя класса, что сохраняет совместимость с AzGuard/`MatrixSubject`).
     - `SitesFilamentUserProvider` оборачивает `PrincipalUserProvider`: в `retrieveById`/`retrieveByCredentials` оборачивает `PrincipalIdentity` в `PanelPrincipalIdentity` (сохраняя фильтр `active = true AND deleted_at IS NULL` и отсутствие `remember_token`), а в `validateCredentials`/`rehashPasswordIfRequired` передаёт внутрь исходный `$user->unwrapPrincipalIdentity()`.
     - `canAccessPanel(Panel $panel)` проверяет реальное наличие доступа к панели через `SiteDecisionGate` (роль/грант на хотя бы один активный сайт установки); отсутствие учётной записи или релизный доступ Студии вне приложения **никогда** не открывают вход в панель.
2. **Привязка Filament к `SiteScope`:**
   - `SitesPanelContextMiddleware` определяет активный сайт административной сессии (из маршрута/домена панели и выбранного `siteId`), проверяет, что сайт активен, принадлежит текущей установке и доступен данному `Principal`. При отсутствии/отзыве доступа к сайту — fail-closed (403), без автоматического переключения на «первый попавшийся сайт».
3. **Единая точка решения для всех примитивов Filament:**
   - `Resource::canViewAny/canView/canCreate/canEdit/canDelete`, кастомные `Action` (`PublishAction`, `DisableBlockDisplayAction`, `InstallPackageAction`), `BulkAction` и `Widget::canView` не проверяют строковые имена ролей напрямую — они делегируют в `SiteDecisionGate::canUiAction($siteScope, $principal, $operationName, $record)`.
   - `Resource::getEloquentQuery()` **всегда** получает запрос через сайт-репозиторий (`forSite($siteScope)`) и прогоняет его через `ScopeResolver::apply(...)`; при `ExactVisibilityUnavailable` возвращается пустой fail-closed запрос (с логированием инцидента), а не нефильтрованная таблица.
   - Видимость и редактируемость полей формы (`Form`) и просмотра (`Infolist`) вычисляются через `SiteFieldPolicy` (например, скрытие и серверное отклонение полей с кодом для Редактора).
   - Выполнение сохранения, публикации, установки пакета, отключения показа блока (C4) и операций магазина в `Action` вызывает `SiteOperationExecutor::execute(...)` (с повторной проверкой прав и версии перед записью) — никаких прямых `Model::update()` в контроллерах/экшенах Filament и никакой прямой записи в чужие таблицы!

### 2.5. Queue, Scheduler, CLI и очистка состояния

1. **Как стыкуется `SiteScope` с `WorkQueueBoundary` и `StoredWorkRunner` CoreX:**
   - CoreX через `ContextRegistrar` уже обеспечивает:
     - `ScopedSyncConnector` для `sync`;
     - `WorkQueueBoundary::stamp()` при постановке задачи (кроме `WorkQueueHandler@fire`);
     - `WorkQueueBoundary::processing()` на `JobProcessing` и `WorkQueueBoundary::finished()` на `JobAttempted`;
     - `StoredWorkRunner::runStored(DataScope $scope, StoredWorkProof $proof, Closure $work, ?OperationKey $attempt = null)` и `WorkScopeRunner::run(DataScope $scope, Closure $work)`.
   - Хост Sites **не расширяет** формат `DataScope`, а вводит `SiteJobPayload` (содержащий только чистые идентификаторы: `installationId`, `siteId`, `locale`, `operationName`, `subjectRef`, `targetIds`, `enqueuedRestoreEpoch`, `idempotencyKey`, без сериализованных Eloquent-моделей и без кэшированных прав).
   - **Постановка в очередь (`SiteQueueDispatcher`):**
     - Всегда фиксирует текущие `SiteScope` + актуальный `DataScope` (для сотрудника — его `DataScope` через `DataScopeFactory::forCurrentPrincipal`, для гостя C7 / планировщика — `DataScope` с `principalKind = 'service'`, или durable outbox-строку владельца с последующим запуском через `StoredWorkRunner::runStored`).
     - Хранит чистые ID и ссылку на объявленную операцию (`operationName`).
   - **Исполнение в воркере (`SiteJobRunner`):**
     1. Внутри `try`: сначала проверяет/активирует физическую область через CoreX (`CurrentWorkScope::assert` / `StoredWorkRunner::runStored` / `WorkScopeRunner::run`). Если после restore сменились `restoreEpoch` или `bindingGeneration`, задача **останавливается** и помечается отклонённой по устаревшей области.
     2. Дополнительно сверяет `payload->enqueuedRestoreEpoch` с текущей `restoreEpoch` из `ScopeAuthority::resolve($account)` (двойная защита на случай асинхронного outbox/нестандартного драйвера).
     3. Загружает свежий `SiteScope` по `siteId` (проверяет принадлежность текущей `installationId` и активность сайта).
     4. Заново прогоняет операцию через `SiteOperationExecutor::execute(...)` (актуальные права, C8–C9 лицензия, версия данных).
     5. В `finally`: вызывает `SiteContextResetter::reset()` (очистка `SiteContextStore`, request/job-кэшей, локальных мемоизаторов, резолверов) + `$container->forgetScopedInstances()` при пакетной/CLI-обработке, гарантируя, что **следующая задача воркера видит полностью чистый контекст**.
2. **Ключи кэша и проекций:**
   - `SiteCacheKeyFactory` включает `installationId` и `siteId` в каждый ключ кэша/проекции сайта.
   - Для любых производных физической привязки (например, прогретые конфиги подключений, верифицированные снимки области, токены/проекции с привязкой к физическому состоянию) в ключ дополнительно включаются `bindingGeneration` и `restoreEpoch`.
   - Ключ кэша **никогда не заменяет** проверку прав в `SiteDecisionGate`.

---

## 3. Проектный каталог классов и методов моста Sites в FlexCMS

> Все классы ниже — **предложение для хоста FlexCMS Sites** (неймспейс `FlexCMS\Sites\*`), не вносящее сайт-специфику в `corex/packages/core`.

### 3.1. Каталог классов и DI-областей

| Класс / Интерфейс (`FlexCMS\Sites\*`) | Слой | DI Scope | Зависимости CoreX | Ответственность |
|---|---|---|---|---|
| `Context\InstallationIdentity` | Value Object | Singleton | — | Неизменяемые `installationId`, boxed `accountId`, `accountSlug`, `accountStatus`. |
| `Context\BoxedInstallationTenantResolver` | Bridge SPI | **Singleton** | `TenantContextResolver`, `TenantContext`, `AccountRef` | Реализация `CoreX\Context\Contracts\TenantContextResolver` вместо `SingleAccountResolver`. |
| `Context\SiteScope` | Value Object | Per-call (явный параметр) | — | Явная область сайта: `installationId`, `accountId`, `siteId`, `locale`, `canonicalDomain`, `domainBindingId`. |
| `Context\StoreChannelBinding` | Value Object | Per-call | — | Проверенная пара/тройка `storeId`, `sellerId`, `channel` для сайта (получена из Store/Commerz, не из CMS). |
| `Context\Viewer` + enum `ViewerKind` | Value Object | Per-call | `Principal` (опционально) | Различает `Visitor`, `GuestCartOwner`, `StaffPrincipal`, `SystemTask`; хранит `subjectId` и `attestedRestoreEpoch`. |
| `Context\SiteExecutionContext` | Value Object | Per-call | `DataScope` (опционально) | Полный неизменяемый контекст операции: `SiteScope`, `Viewer`, `channel`, `?DataScope`, `?StoreChannelBinding`, `currentRestoreEpoch`. |
| `Context\SiteContextStore` | Runtime State | **Scoped** | — | Текущий `SiteExecutionContext` для периметра (middleware, AzGuard-панель `'sites'`); строго сбрасывается в `finally`. |
| `Context\SiteContextResetter` | Lifecycle | Scoped | `Container` | Единый сброс `SiteContextStore`, request-кэшей и хост-резолверов в `finally` (HTTP, CLI, Queue, смена сайта). |
| `Ingress\TrustedDomainNormalizer` | Ingress | Singleton | — | Нормализация домена только из доверенного веб-сервера/прокси; отбрасывание спорных заголовков. |
| `Ingress\SiteDomainResolver` | Ingress | Scoped | — | Поиск в `sit_domains`, отказ при 0 или >1 активных привязках, проверка алиаса на канонический домен. |
| `Ingress\ResolveSiteHttpContextMiddleware` | HTTP Middleware | Scoped | `TenantContextResolver`, `ScopeAuthority` | Определение `SiteScope` до контента, редирект проверенного алиаса, очистка в `finally`. |
| `Ingress\SiteWorkContextFactory` | Context Factory | Scoped | `TenantContextResolver`, `ScopeAuthority`, `DataScopeFactory`, `ScopeIdentity` | Единая сборка `SiteExecutionContext` для HTTP, PHP, CLI и Queue; генерация сервисного `DataScope` при необходимости. |
| `Operations\SiteOperationRegistry` | Operations | Singleton | — | Реестр допустимых операций, каналов, требований к `ViewerKind`, `StoreChannelBinding` и `DataScope`. |
| `Operations\SiteOperationRequest` | DTO | Per-call | — | Типизированный запрос операции; жёстко отклоняет `account`/`seller`/`role` из пользовательского ввода. |
| `Operations\SiteOperationHandler` | Contract | SPI (хост) | Совместим с границей `OperationHandler::handle(): array` | Контракт обработчика операции: принимает `(SiteExecutionContext, SiteOperationRequest)` и возвращает массив на границе. |
| `Operations\SiteOperationExecutor` | Single Entry | Scoped | `WorkScopeRunner`, `CurrentWorkScope` | Единая точка исполнения (включая внутренние вызовы): конвейер проверок + вызов `SiteOperationHandler` + `finally`-очистка. |
| `Security\SiteDecisionGate` | Single Decision | Scoped | `AccessChecker`, `ScopeResolver` | Единая точка решения: ветвь Сотрудника vs Гостя vs Задачи, явный запрет решающий, по умолчанию отказ. |
| `Security\EntitlementActionGate` | C8–C9 Gate | Scoped | — | Проверка статуса модуля и лицензии; проверка авторизованного повтора принятого заказа **до** запрета новой продажи. |
| `Security\GuestAccessPolicy` | Guest Branch | Scoped | `ScopeAuthority` | Правила для `Visitor` и `GuestCartOwner`: только опубликованное и свои C7-операции, проверка `restoreEpoch`, запрет раскрытия чужой корзины. |
| `Security\SiteBlockPolicy` | C4 / C9 Policy | Scoped | — | Раздельные проверки `install`, `disable_display` (C4 fallback) и `publish` по `(siteId, packageId)`; принудительное закрытие показа при отзыве права. |
| `Security\SiteFieldPolicy` | Field Policy | Scoped | `DataScopeAuthorizer` | Гость: белый список опубликованных полей и версий изображений. Сотрудник: пересечение CoreX `DataScopeAuthorizer` с сайт-политикой полей. |
| `Security\SitesAzGuardPanelBridge` | Access Bridge | Singleton / Scoped | `AzGuard`, `AuthOptions::$policyPanels` | Регистрация AzGuard-панели `'sites'` и привязка видимости/решений к текущему `SiteScope` (fail-closed при отсутствии контекста). |
| `Persistence\SiteScopedRepository` | Persistence Contract | Scoped | `ScopeResolver` | Базовый контракт репозиториев: все методы чтения/записи принимают `SiteScope` первым аргументом; unscoped `find($id)` запрещены. |
| `Filament\PanelPrincipalIdentity` | Filament Bridge | Value Object | `Principal`, `PrincipalIdentity` | Обёртка над `PrincipalIdentity`, реализующая `Authenticatable`, `Principal`, `FilamentUser`, `HasName` с тем же `getMorphClass()`. |
| `Filament\SitesFilamentUserProvider` | Filament Bridge | Auth Provider | `PrincipalUserProvider` | Декоратор над `PrincipalUserProvider`: отдаёт `PanelPrincipalIdentity`, разворачивает `PrincipalIdentity` для `validateCredentials`/`rehashPasswordIfRequired`. |
| `Filament\SitesPanelContextMiddleware` | Filament Bridge | Scoped | `AccessChecker` | Привязка сессии панели к активному доступному `SiteScope` и сброс контекста в `finally`. |
| `Queue\SiteJobPayload` | Queue DTO | Value Object | `DataScope` (отдельно через CoreX) | Чистые ID (`installationId`, `siteId`, `operationName`, `targetIds`, `enqueuedRestoreEpoch`, `idempotencyKey`). |
| `Queue\SiteQueueDispatcher` | Queue Bridge | Scoped | `DataScopeFactory`, `StoredWorkIssuer` | Безопасная постановка задач от сотрудника, гостя C7 или планировщика с фиксацией `SiteScope` и актуальной эпохи. |
| `Queue\SiteJobRunner` | Queue Bridge | Scoped | `StoredWorkRunner`, `WorkScopeRunner`, `CurrentWorkScope`, `ScopeAuthority` | Восстановление области, отказ при устаревшей `restoreEpoch`/`bindingGeneration`, повторное решение в `SiteOperationExecutor`, сброс в `finally`. |
| `Cache\SiteCacheKeyFactory` | Cache Bridge | Singleton | — | Формирование ключей с `installationId`, `siteId`, а для производных физ. привязки — ещё `bindingGeneration` и `restoreEpoch`. |
| `Laravel\SitesCoreXBridgeRegistrar` | Host Registrar | Registrar | `CoreOptions`, `AuthOptions` | Подключение всех биндингов хоста Sites в приложении FlexCMS без модификации `corex/packages/core`. |

### 3.2. Фрагменты проектных сигнатур моста Sites (PHP 8.3+)

#### А. Boxed-идентичность, `SiteScope`, `Viewer` и контекст выполнения

```php
<?php

declare(strict_types=1);

namespace FlexCMS\Sites\Context;

use CoreX\Context\Contracts\Principal;
use CoreX\Context\Contracts\TenantContextResolver;
use CoreX\Context\Data\AccountRef;
use CoreX\Context\Data\TenantContext;
use CoreX\Data\Data\DataScope;
use CoreX\Data\Data\ScopeIdentity;

final readonly class InstallationIdentity
{
    public function __construct(
        public string $installationId,
        public string $accountId,
        public string $accountSlug,
        public string $accountStatus,
    ) {
        ScopeIdentity::opaque($installationId);
        ScopeIdentity::opaque($accountId);
    }
}

/**
 * Регистрируется хостом в CoreOptions::$tenantContextResolver вместо SingleAccountResolver.
 * Не хранит per-request/per-site состояние (контракт зарегистрирован как singleton).
 */
final readonly class BoxedInstallationTenantResolver implements TenantContextResolver
{
    public function __construct(
        private InstallationIdentity $installation,
    ) {}

    public function current(): TenantContext
    {
        return new TenantContext(
            account: new AccountRef(
                id: $this->installation->accountId,
                slug: $this->installation->accountSlug,
                status: $this->installation->accountStatus,
                features: [],
                limits: [],
            ),
            workspace: null,
            boxed: true,
        );
    }
}

final readonly class SiteScope
{
    public function __construct(
        public string $installationId,
        public string $accountId,
        public string $siteId,
        public string $locale,          // В W1: 'ru'
        public string $canonicalDomain,
        public string $domainBindingId,
    ) {
        ScopeIdentity::opaque($installationId);
        ScopeIdentity::opaque($accountId);
        ScopeIdentity::opaque($siteId);
    }
}

final readonly class StoreChannelBinding
{
    public function __construct(
        public string $siteId,
        public string $storeId,
        public string $sellerId,
        public string $channel,
    ) {}
}

enum ViewerKind: string
{
    case Visitor = 'visitor';
    case GuestCartOwner = 'guest_cart_owner';
    case StaffPrincipal = 'staff_principal';
    case SystemTask = 'system_task';
}

final readonly class Viewer
{
    private function __construct(
        public ViewerKind $kind,
        public ?string $subjectId,
        public ?Principal $principal,
        public ?string $attestedRestoreEpoch,
    ) {}

    public static function visitor(): self
    {
        return new self(ViewerKind::Visitor, null, null, null);
    }

    public static function guestCartOwner(string $subjectId, string $attestedRestoreEpoch): self
    {
        ScopeIdentity::opaque($subjectId);

        return new self(ViewerKind::GuestCartOwner, $subjectId, null, $attestedRestoreEpoch);
    }

    public static function staff(Principal $principal): self
    {
        return new self(ViewerKind::StaffPrincipal, $principal->principalId(), $principal, null);
    }

    public static function systemTask(string $taskIdentity): self
    {
        ScopeIdentity::opaque($taskIdentity);

        return new self(ViewerKind::SystemTask, $taskIdentity, null, null);
    }
}

final readonly class SiteExecutionContext
{
    public function __construct(
        public SiteScope $site,
        public Viewer $viewer,
        public string $entryChannel, // 'public_http' | 'filament_panel' | 'queue_worker' | 'cli_scheduler' | 'internal'
        public string $currentRestoreEpoch,
        public ?DataScope $dataScope = null,
        public ?StoreChannelBinding $store = null,
    ) {}
}
```

#### Б. Входной домен, сброс контекста и построение ограниченного `DataScope` для гостя/задачи

```php
<?php

declare(strict_types=1);

namespace FlexCMS\Sites\Ingress;

use CoreX\Context\Data\PhysicalBinding;
use CoreX\Data\Data\DataScope;
use CoreX\Data\Data\ScopeIdentity;
use FlexCMS\Sites\Context\SiteExecutionContext;
use FlexCMS\Sites\Context\SiteScope;
use FlexCMS\Sites\Context\Viewer;

final readonly class DomainResolution
{
    private function __construct(
        public string $outcome, // 'canonical' | 'alias_redirect' | 'unknown' | 'disputed'
        public ?SiteScope $siteScope,
        public ?string $redirectCanonicalUrl,
    ) {}
}

interface SiteDomainResolver
{
    /**
     * Ищет активную привязку в sit_domains для уже нормализованного хоста.
     * >1 активной записи => outcome 'disputed' (fail-closed).
     * Алиас => outcome 'alias_redirect' только после проверки канонического домена.
     */
    public function resolveNormalizedHost(string $normalizedHost, string $installationId): DomainResolution;

    /** Для PHP / CLI / Queue: загрузка активного SiteScope по зарегистрированному siteId. */
    public function resolveBySiteId(string $siteId, string $installationId): SiteScope;
}

interface SiteWorkContextFactory
{
    public function forHttp(SiteScope $site, Viewer $viewer, string $entryChannel): SiteExecutionContext;

    public function forBackground(string $siteId, Viewer $viewer, string $entryChannel, ?DataScope $incomingScope = null): SiteExecutionContext;

    /**
     * Строит ограниченный host-service DataScope, если гостевой/системной операции нужен DataScope v3.
     * Валидирует через ScopeIdentity::principal('service', ...). Никогда не подставляет 'user'.
     */
    public function buildRestrictedHostDataScope(SiteScope $site, PhysicalBinding $binding, string $purpose): DataScope;
}

interface SiteContextResetter
{
    /** Вызывается строго в finally на HTTP, Filament, Queue, CLI и при переключении сайта. */
    public function reset(): void;
}
```

#### В. Единая точка решения, C8–C9, C4/C9, поля и репозиторный контракт

```php
<?php

declare(strict_types=1);

namespace FlexCMS\Sites\Operations;

use FlexCMS\Sites\Context\SiteExecutionContext;

final readonly class SiteOperationRequest
{
    /** @param array<string, mixed> $payload */
    public function __construct(
        public string $operationName,
        public array $payload,
        public ?string $idempotencyKey = null,
        public ?int $expectedVersion = null,
    ) {
        // Обязательный инвариант C2: запрет account/seller/role из пользовательского тела.
    }
}

/**
 * Контракт обработчика операции на границе FlexCMS Sites (массив на выходе — согласовано с OperationHandler::handle CoreX).
 */
interface SiteOperationHandler
{
    /** @return array<string, mixed> */
    public function handle(SiteExecutionContext $context, SiteOperationRequest $request): array;
}

interface SiteOperationExecutor
{
    /**
     * Единая точка входа для HTTP, Filament, Queue, CLI и внутренних вызовов.
     * 1) Реестр операции и канала;
     * 2) Валидация области и вида действия;
     * 3) Приоритетная проверка авторизованного повтора принятого заказа (до запрета новой продажи);
     * 4) EntitlementActionGate (C8–C9);
     * 5) SiteDecisionGate (ветвь Сотрудника через AccessChecker / ветвь Гостя / ветвь Задачи);
     * 6) Выполнение обработчика (видимость строк до выборки, поля через SiteFieldPolicy, повторная проверка прав и версии перед записью);
     * 7) Очистка контекста в finally (если контекст открыт этим вызовом).
     *
     * @return array<string, mixed>
     */
    public function execute(SiteExecutionContext $context, SiteOperationRequest $request): array;
}
```

```php
<?php

declare(strict_types=1);

namespace FlexCMS\Sites\Security;

use CoreX\Data\Data\FieldSelection;
use CoreX\Data\Data\RecordRef;
use CoreX\Data\Enums\FieldUse;
use FlexCMS\Sites\Context\SiteExecutionContext;
use FlexCMS\Sites\Context\SiteScope;
use FlexCMS\Sites\Operations\SiteOperationRequest;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final readonly class AccessDecision
{
    public function __construct(
        public bool $allowed,
        public string $reasonCode, // 'allowed' | 'explicit_deny' | 'default_deny' | 'stale_epoch' | 'license_blocked' | ...
    ) {}
}

interface SiteDecisionGate
{
    public function decideOperation(SiteExecutionContext $context, SiteOperationRequest $request, ?object $record = null): AccessDecision;

    /**
     * Повторная проверка прав (и списка всех затронутых записей, например при публикации набора)
     * непосредственно перед фиксацией записи в БД.
     *
     * @param iterable<object> $affectedRecords
     */
    public function recheckBeforeWrite(SiteExecutionContext $context, SiteOperationRequest $request, iterable $affectedRecords): AccessDecision;

    /**
     * Применяет обязательный фильтр site_id и (для сотрудника) CoreX ScopeResolver::apply().
     * Для гостя применяет только предикат опубликованного/собственного ресурса.
     *
     * @param Builder<Model> $query
     * @return Builder<Model>
     */
    public function scopeQuery(Builder $query, SiteExecutionContext $context, string $entityKey, string $action): Builder;
}

interface EntitlementActionGate
{
    /**
     * Для C7 сначала проверяет, является ли запрос авторизованным повтором уже принятого заказа,
     * и только для новой продажи применяет лицензионный запрет.
     */
    public function check(SiteExecutionContext $context, SiteOperationRequest $request): AccessDecision;
}

interface SiteBlockPolicy
{
    public function canInstallPackage(SiteExecutionContext $context, string $packageId, string $sourceId): AccessDecision;

    /** Отдельное право C4: только перевод опубликованных экземпляров в резервный вид. */
    public function canDisablePublishedDisplay(SiteExecutionContext $context, string $packageId): AccessDecision;

    /** Возврат показа или добавление размещения подтверждает только Выпускающий. */
    public function canPublishPlacementChange(SiteExecutionContext $context, string $packageId): AccessDecision;

    /** Принудительно закрывает показ в области при отзыве внешнего права. */
    public function enforceExternalRevocation(SiteScope $scope, string $packageId, string $reason): void;
}

interface SiteFieldPolicy
{
    /**
     * Возвращает разрешённый поднабор полей до отдачи результата / до применения мутации.
     * Гость: только опубликованные поля и разрешённые варианты медиа.
     * Сотрудник: пересечение CoreX DataScopeAuthorizer::authorize(...) с сайт-политикой полей.
     *
     * @return list<string>
     */
    public function filterAllowedFields(
        SiteExecutionContext $context,
        RecordRef $record,
        FieldSelection $requestedFields,
        FieldUse $use,
    ): array;
}
```

```php
<?php

declare(strict_types=1);

namespace FlexCMS\Sites\Persistence;

use FlexCMS\Sites\Context\SiteScope;

/**
 * Базовое правило хранилища C2:
 * каждый метод чтения/записи принимает SiteScope явно. Необластные findById($id) запрещены.
 */
interface SitePageRepository
{
    public function findPublishedBySlug(SiteScope $scope, string $slug): ?array;

    public function findForStaffById(SiteScope $scope, string $pageId): ?object;

    /**
     * Атомарное переключение публикации набора страниц после повторной проверки прав и версий.
     *
     * @param array<string, int> $expectedPageVersions Map<pageId, expectedVersion>
     */
    public function commitPublicationSet(SiteScope $scope, string $releaseId, array $expectedPageVersions): void;
}

interface GuestCartRepository
{
    public function findOwnedCart(SiteScope $scope, string $cartId, string $ownerSubjectId, string $restoreEpoch): ?array;

    public function findAcceptedOrderSnapshotByKey(SiteScope $scope, string $idempotencyKey, string $ownerSubjectId): ?array;
}
```

#### Г. Мост Filament и мост Queue / Cache

```php
<?php

declare(strict_types=1);

namespace FlexCMS\Sites\Filament;

use CoreX\Access\Identity\Laravel\PrincipalUserProvider;
use CoreX\Access\Laravel\PrincipalIdentity;
use CoreX\Context\Contracts\Principal;
use CoreX\Context\Enums\PrincipalType;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\UserProvider;

/**
 * Обёртка хоста над final readonly PrincipalIdentity для панели Filament.
 * В реализации добавляются интерфейсы Filament (FilamentUser, HasName).
 */
final readonly class PanelPrincipalIdentity implements Authenticatable, Principal
{
    public function __construct(
        private PrincipalIdentity $inner,
        private string $displayName,
        private string $email,
    ) {}

    public function unwrapPrincipalIdentity(): PrincipalIdentity
    {
        return $this->inner;
    }

    public function principalType(): PrincipalType { return $this->inner->principalType(); }
    public function principalId(): string { return $this->inner->principalId(); }
    public function getMorphClass(): string { return $this->inner->getMorphClass(); }
    public function getAuthIdentifierName(): string { return $this->inner->getAuthIdentifierName(); }
    public function getAuthIdentifier(): string { return $this->inner->getAuthIdentifier(); }
    public function getAuthPasswordName(): string { return $this->inner->getAuthPasswordName(); }
    public function getAuthPassword(): string { return $this->inner->getAuthPassword(); }
    public function getRememberToken(): ?string { return null; }
    public function setRememberToken(mixed $value): void {}
    public function getRememberTokenName(): string { return ''; }
    public function displayName(): string { return $this->displayName; }
    public function email(): string { return $this->email; }
}

final readonly class SitesFilamentUserProvider implements UserProvider
{
    public function __construct(
        private PrincipalUserProvider $inner,
        // + чтение displayName/email из таблицы identity по AuthOptions
    ) {}

    public function retrieveById($identifier): ?Authenticatable { /* wrap PrincipalIdentity -> PanelPrincipalIdentity */ }
    public function retrieveByToken($identifier, mixed $token): ?Authenticatable { return null; }
    public function updateRememberToken(Authenticatable $user, mixed $token): void {}
    public function retrieveByCredentials(array $credentials): ?Authenticatable { /* wrap PrincipalIdentity */ }
    public function validateCredentials(Authenticatable $user, array $credentials): bool
    {
        $target = $user instanceof PanelPrincipalIdentity ? $user->unwrapPrincipalIdentity() : $user;

        return $this->inner->validateCredentials($target, $credentials);
    }
    public function rehashPasswordIfRequired(Authenticatable $user, array $credentials, bool $force = false): void
    {
        $target = $user instanceof PanelPrincipalIdentity ? $user->unwrapPrincipalIdentity() : $user;
        $this->inner->rehashPasswordIfRequired($target, $credentials, $force);
    }
}
```

```php
<?php

declare(strict_types=1);

namespace FlexCMS\Sites\Queue;

use CoreX\Context\Data\OperationKey;
use CoreX\Context\Data\StoredWorkProof;
use CoreX\Data\Data\DataScope;
use FlexCMS\Sites\Context\SiteExecutionContext;

/** Хранит только чистые идентификаторы и ссылку на операцию (без моделей и кэшированных прав). */
final readonly class SiteJobPayload
{
    /** @param array<string, string|int|bool|null> $arguments */
    public function __construct(
        public string $installationId,
        public string $siteId,
        public string $operationName,
        public string $viewerKind,
        public ?string $subjectId,
        public string $enqueuedRestoreEpoch,
        public array $arguments,
        public ?string $idempotencyKey = null,
    ) {}
}

interface SiteQueueDispatcher
{
    public function dispatch(SiteExecutionContext $context, SiteJobPayload $payload): void;
}

interface SiteJobRunner
{
    /**
     * Запускает отложенную операцию через CoreX StoredWorkRunner/WorkScopeRunner,
     * отклоняет задачу при устаревших restoreEpoch/bindingGeneration,
     * повторно проверяет права в SiteOperationExecutor и чистит контекст в finally.
     */
    public function run(
        DataScope $scope,
        SiteJobPayload $payload,
        ?StoredWorkProof $proof = null,
        ?OperationKey $attempt = null,
    ): void;
}
```

```php
<?php

declare(strict_types=1);

namespace FlexCMS\Sites\Cache;

use CoreX\Data\Data\DataScope;
use FlexCMS\Sites\Context\SiteScope;

interface SiteCacheKeyFactory
{
    /** Ключ для сайт-проекции/кэша (всегда включает installationId и siteId). */
    public function forSite(SiteScope $scope, string $namespace, string $key): string;

    /** Ключ для производных физической привязки (дополнительно включает bindingGeneration и restoreEpoch). */
    public function forPhysicalBinding(SiteScope $scope, DataScope $dataScope, string $namespace, string $key): string;
}
```

---

## 4. Чёткое разделение: Существующее vs Предложение к хосту vs Минимальная потребность в upstream

| Область | Существующее в CoreX (используем как есть) | Предложение к хосту FlexCMS Sites | Минимальная потребность в upstream (только если подтвердится проверкой среза) |
|---|---|---|---|
| **Boxed-установка** | `TenantContextResolver`, `CoreOptions::$tenantContextResolver`, `ScopeAuthority`, `DatabaseScopeControl` | `InstallationIdentity` + `BoxedInstallationTenantResolver` (без константы `SingleAccountResolver`) | **Условно:** если `BoxedWorkScopeDirectory` не читает `TenantContextResolver::current()`, сделать чтение из `TenantContextResolver` (или разрешить хост-биндинг). |
| **Область сайта и домен** | — (не область CoreX) | `SiteScope`, `sit_domains`, `TrustedDomainNormalizer`, `SiteDomainResolver`, `ResolveSiteHttpContextMiddleware` | **Нет** (0 правок в core). |
| **Гость и `DataScope v3`** | `DataScope v3`, `ScopeIdentity::principal('service', ...)`, `DataScopeCodec` | `Viewer`, `GuestAccessPolicy`, host read projection для витрины, `principalKind = 'service'` при необходимости `DataScope` | **Условно:** если `VerifiedWorkScope::run`/`StoredWorkRunner::runStored` или `WorkQueueBoundary::stamp` падают на `principalKind = 'service'` без `Auth::user()`, добавить поддержку явного service-principal (без подстановки `user`). |
| **RBAC и видимость строк** | `AccessChecker`, `ScopeResolver`, `PanelAccessChecker`, `AuthOptions::$policyPanels`, `ProvidesAccessScope`, `RoleMatrixCompiler`, `ScopeMapVersions`, `ModuleEnabled`/`ModuleDisabled` | `SiteDecisionGate`, `SitesAzGuardPanelBridge` (панель `'sites'` в `policy_panels`), пер-сайтовые гранты/запреты, `SiteBlockPolicy` (C4/C9), `EntitlementActionGate` (C8–C9) | **Нет** при использовании `policy_panels` + хост-декорации; **опционально** в будущем — передача host-extensions в `RecordContext`. |
| **Политика полей** | `DataScopeAuthorizer::authorize(...)`, `ScopedFieldPolicy` | `SiteFieldPolicy` (композиция над `DataScopeAuthorizer` для сотрудников + строгий белый список для гостя) | **Нет** для W1 (композиция обходит принудительный alias `AccessBindingsRegistrar` без переписывания core). |
| **Filament** | `PrincipalIdentity`, `PrincipalUserProvider`, `AuthOptions` (`corex-principal`) | `PanelPrincipalIdentity`, `SitesFilamentUserProvider`, `SitesPanelContextMiddleware`, ресурсы/экшены через `SiteOperationExecutor` | **Нет** (Filament не тащим в `corex-access`). |
| **Queue / Scheduler / Cleanup** | `ScopedSyncConnector`, `WorkQueueBoundary`, `StoredWorkRunner`, `WorkScopeRunner`, `CurrentWorkScope`, `WorkerErrorOccurred -> forgetScopedInstances` | `SiteJobPayload`, `SiteQueueDispatcher`, `SiteJobRunner`, `SiteContextResetter` (`finally`), `SiteCacheKeyFactory` | **Условно:** если `WorkQueueBoundary::stamp` нельзя отключить/обернуть для гостевого dispatch без `Auth::user()`, добавить точку расширения или использовать `StoredWorkRunner` через outbox хоста. |
| **Согласование с FlexCRM** | Контракт границы массива `OperationHandler::handle` | Общие форматы входов, денежных снимков, категорий отказов и идентичности событий; **в W1 CRM не меняем** | **Нет.** Теневая сверка (`Catalog`, `Pricing`, `Stock`, `OrderBilling`, `Subscription`) и дозаполнение исторических снимков (с выносом пробелов в отчёт без подстановки текущей цены) вынесены на этап после доказательства равенства двух чтений. |

---

## 5. Пошаговый план внедрения, зависимости и матрица тестов

### 5.1. Граф зависимостей шагов

```text
[Шаг 0: Верификация непредставленных классов среза]
        │
        ▼
[Шаг 1: Boxed InstallationIdentity + SiteScope + sit_domains + finally-сброс]  (T03, T06)
        │
        ├─────────────────────────────────────────────┐
        ▼                                             ▼
[Шаг 2: Единая точка решения + Реестр +       [Шаг 5: Репозиторный барьер SiteScope
 Ветвь гостя + Проекция витрины + Поля]        и ключи кэша]  (T06, T07)
   (T07, T09, T10, T15)                               │
        │                                             │
        ├──────────────────────────┐                  │
        ▼                          ▼                  ▼
[Шаг 3: Ветвь сотрудника +   [Шаг 4: C8–C9 + C7     [Шаг 6: Queue / Scheduler /
 AzGuard 'sites' + C4/C9 +    Повтор заказа +        RestoreEpoch + Очистка
 Мост Filament]               StoreChannelBinding]   воркера]
  (T11, T12, T16, T17)         (T10, T15, T18)        (T03, T11, T17, T18)
```

### 5.2. Пошаговый план, зависимости и обязательные тесты (позитивные и отрицательные)

| Шаг | Зависимости | Задачи / Приёмка | Состав работ (классы) | Обязательные позитивные тесты | Обязательные отрицательные тесты (по C2) |
|---|---|---|---|---|---|
| **Шаг 0. Инспекция среза** | — | До старта T03 | Проверка `PrincipalType`, `BoxedWorkScopeDirectory`, `DatabaseScopeControl`, `AuthenticatedWorkPrincipal`, `VerifiedWorkScope`, `WorkQueueBoundary`, `ScopedFieldPolicy`, `CoreXAccessContextMapper`, `EffectiveWorkspaceScope`. | Фиксация протокола совместимости (нужен ли условный upstream-патч для `service`-principal или `BoxedWorkScopeDirectory`). | Подтверждение отсутствия скрытого fallback на `SingleAccountResolver::ACCOUNT_ID` и отсутствия неявного workspace-скоупа. |
| **Шаг 1. Boxed-установка, `sit_domains`, `SiteScope` и `finally`-очистка** | Шаг 0 | T03, T06 / J1, J2 | `InstallationIdentity`, `BoxedInstallationTenantResolver`, `SiteScope`, `TrustedDomainNormalizer`, `SiteDomainResolver`, `ResolveSiteHttpContextMiddleware`, `SiteContextStore`, `SiteContextResetter`. | 1) Две boxed-установки имеют разные `installationId`/`accountId` (не равные `00000000-0000-7000-8000-000000000000`).<br>2) Канонический домен из `sit_domains` собирает `SiteScope` (`locale = 'ru'`).<br>3) Проверенный алиас редиректит на канонический домен того же сайта.<br>4) После исключения в обработчике `SiteContextStore` и request-кэши пусты. | 1) Неизвестный домен отклоняется до любого SQL к контенту.<br>2) Спорная привязка (>1 активной записи в `sit_domains`) → fail-closed.<br>3) Поддельный `X-Forwarded-Host` от недоверенного источника игнорируется/отклоняется.<br>4) Алиас на неактивный/чужой канонический домен не редиректит.<br>5) После запроса к Сайту A следующий запрос к Сайту B не видит данных/кэша Сайта A. |
| **Шаг 2. Единая точка решения, ветвь Гостя, проекция витрины и `SiteFieldPolicy`** | Шаг 1 | T07, T09, T10 / J1, J3 | `SiteOperationRegistry`, `SiteOperationRequest`, `SiteOperationExecutor`, `SiteDecisionGate`, `GuestAccessPolicy`, `SiteFieldPolicy`, `PublishedSiteReadProjection`. | 1) **Посетитель** читает опубликованные поля, разрешённую версию изображения и предложения своего сайта без подстановки сотрудника.<br>2) Внутренние вызовы проходят через тот же `SiteOperationExecutor`. | 1) **Посетитель:** запрос оригинала изображения, черновика или карточки другого сайта не раскрывает факта их существования.<br>2) Передача `account`/`seller`/`role` в теле запроса отклоняется на границе.<br>3) Незарегистрированная операция или запрещённый канал → отказ по умолчанию.<br>4) Попытка сконструировать `DataScope` с `principalKind = 'guest'` отклоняется `ScopeIdentity`. |
| **Шаг 3. Ветвь Сотрудника, AzGuard `'sites'`, C4/C9 и мост Filament** | Шаг 1, Шаг 2 | T11, T12, T16, T17 / J2, J5, J6 | `SitesAzGuardPanelBridge` (`policy_panels`), `SiteBlockPolicy`, `PanelPrincipalIdentity`, `SitesFilamentUserProvider`, `SitesPanelContextMiddleware`, Filament Resources/Actions поверх `SiteOperationExecutor`. | 1) Вход живого сотрудника через `SitesFilamentUserProvider` (сохраняется проверка `active = true AND deleted_at IS NULL`).<br>2) **Редактор:** редактирует разрешённые поля, сохраняет черновик, открывает персональное превью.<br>3) **Выпускающий:** публикует набор после проверки всех документов.<br>4) **Администратор установленного продукта:** устанавливает разрешённый пакет с отчётом совместимости; по отдельному праву C4 переводит опубликованный блок на резервный вид. | 1) Деактивированный пользователь мгновенно теряет сессию на следующем запросе.<br>2) **Редактор:** отказ на запись кода/скриптов, на публикацию и на доступ к заказам.<br>3) **Выпускающий (гонка):** потеря права на одну страницу между превью и подтверждением (или смена версии) → откат всего набора, указатель публикации не переключается.<br>4) **Администратор продукта:** отказ на произвольный источник пакета, публикацию черновика, изменение размещений и на автовозврат показа после повторного включения; наличие роли «админ» без права на конкретный `(siteId, packageId)` → отказ.<br>5) Отзыв внешнего права принудительно закрывает показ в области.<br>6) **Студия:** наличие релизного доступа вне приложения не создаёт доступа в панель Filament.<br>7) Модель с `ProvidesAccessScope` без `policy_panels` → fail-closed (`ExactVisibilityUnavailable`).<br>8) Явный запрет (`explicit deny`) перебивает групповое/ролевое разрешение. |
| **Шаг 4. Магазин (`StoreChannelBinding`), C8–C9 лицензия и C7 гостевая корзина/квитанция** | Шаг 2, Шаг 3 | T10, T15, T18 / J3, J7, J8 | `StoreChannelBinding`, `EntitlementActionGate`, `GuestCartRepository`, операции C7 и оператора магазина. | 1) **Владелец гостевой корзины:** работает со своей корзиной и читает свою квитанцию по выданному доступу.<br>2) **Авторизованный повтор принятого заказа:** при активном запрете *новой* продажи (C8–C9) авторизованный повтор уже принятого заказа возвращает неизменяемый снимок.<br>3) **Оператор магазина:** просматривает историю и выполняет разрешённое обслуживание в своём канале. | 1) **Владелец гостевой корзины:** знание ID/ключа чужой корзины или ключа команды/URL не даёт доступа и не раскрывает результат.<br>2) Новая продажа при запрете C8–C9 отклоняется (повтор чужого заказа не проходит авторизацию субъекта).<br>3) **Оператор магазина:** отказ на изменение лицензии, исходной суммы заказа и чтение/изменение данных другого сайта/области.<br>4) Ни одна роль не имеет прямой записи в чужие таблицы (проверка контракта владения). |
| **Шаг 5. Репозиторный барьер `SiteScope` и кэш** | Шаг 1 | T06, T07 / J1, J5 | `SiteScopedRepository` (все доменные репозитории), `SiteCacheKeyFactory`, архитектурный статический тест. | 1) Все методы чтения/записи доменных репозиториев принимают `SiteScope` явно.<br>2) Ключи кэша содержат `siteId`, а производные физ. привязки — `bindingGeneration` и `restoreEpoch`. | 1) Архитектурный/рефлексионный тест падает при появлении любого необластного метода (`find($id)` без `SiteScope`) в репозиториях сайта.<br>2) Совпадение ключа кэша/теплого кэша не обходит проверку `SiteDecisionGate` при отзыве прав. |
| **Шаг 6. Очередь, Планировщик, CLI и сценарий Restore (`restoreEpoch`)** | Шаг 1–5 | T03, T11, T17, T18 / J2, J7, J8 | `SiteJobPayload`, `SiteQueueDispatcher`, `SiteJobRunner`, интеграция с `WorkQueueBoundary` / `StoredWorkRunner`, операция `sites.guest.reverify_demo_subject`. | 1) Задача очереди (от сотрудника, C7-гостя и планировщика) переносит чистые ID + `siteId` + физическую область, перепроверяет права на момент исполнения и успешно завершается.<br>2) Демонстрационное повторное удостоверение субъекта после restore проходит только через уполномоченного оператора с записью в аудит. | 1) **Планировщик и исполнитель:** задача, поставленная до restore (старая `restoreEpoch` или `bindingGeneration`), останавливается без мутаций.<br>2) Задача, у субъекта которой отозвали права после постановки в очередь, отклоняется при исполнении.<br>3) Следующая задача в том же воркере (в т.ч. после исключения в предыдущей) видит чистый `SiteContextStore` и чистые scoped-инстансы.<br>4) После restore старое удостоверение владельца гостевой корзины/квитанции отклоняется; при невозможности подтвердить владение данные не выдаются постороннему. |

---

### Короткий чек-лист готовности C2 для W1 (условие утверждения)
- Добавление необязательного поля в контракт операции не расширяет полномочия (по умолчанию поле не входит в `SiteFieldPolicy`).
- Изменение идентичности (`installationId`/`accountId`/`siteId`) выполняется только через явное новое отображение, без мутации исторических снимков заказов.
- Матрица отрицательных тестов всех 8 субъектов из C2 и очистка контекста между сайтами/заданиями (`finally`) зелёные в CI.
- В W1 код FlexCRM не модифицируется; все адаптеры и проверки С2 замкнуты в хосте FlexCMS Sites поверх существующих SPI CoreX.
