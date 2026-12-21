# Вклад AGY Neon · Обнаружение, панель и включение модулей

Первичный авторский вариант для разбора, 15.12.2026 · AGY Gemini 4 Neon XHigh · `d3982a77-e7b2-4ec6-a516-08811788274a`. Здесь сохранены альтернативы имён, классов и псевдокод соавтора. Решения по их применению, снятые дубли и ограничения находятся в [сверке](../integration-checks.md). **Для реализации использовать [согласованный каталог](../../../specs/modules/README.md)**. Листинги ниже не проверялись исполнением.

---

Ниже — архитектурный вклад в детальный план интеграции модулей **FlexCMS** с **CoreX**, **Packman** и **Filament 5** на основе зафиксированных границ **C1**, **C9** и фактического кода контрактов upstream.

Везде соблюдены три правила разметки:
- **`[Существует · Upstream]`** — только классы, интерфейсы и методы, подтверждённые в приведённых исходниках (без домысливания скрытых методов DTO/Enum).
- **`[Проект · Хост]`** — новые типы и сигнатуры в репозитории хоста FlexCMS (без раздувания `CoreX`/`Packman`).
- **`[Мин. потребность · Upstream]`** — узкие точечные требования/точки проверки в P1 для upstream, только там, где без них хосту пришлось бы опираться на `#[Internal]`-классы или обходить инварианты.

---

## 1. Разделение границ: Существующее · Хост · Минимальный Upstream

| Контур | `[Существует · Upstream]` | `[Проект · Хост]` (FlexCMS) | `[Мин. потребность · Upstream]` |
|---|---|---|---|
| **Реестр и discovery модулей** | `ModuleDefinition`, `ModuleDiscovery` (`SpiKind::Implement`), `ModuleRegistrar` (`SpiKind::Implement`), `ModuleRegistry` (`SpiKind::Call`, компилируется `modules:compile`), `WithSchema`/`OwnsSchema`, `SchemaSetProvider`, `ManifestSectionCompiler` | Явный план провайдеров профилей `cms`/`store` (отключён авто-discovery Laravel для непроверенных пакетов); `ProfiledModuleDiscovery` (фильтр профиля и проверка коллизий); `*Module extends ModuleDefinition` для пакетов хоста | Подтвердить в P1, что `modules:compile` разрешает `ModuleDiscovery` из контейнера (не зашит internal-сканер), чтобы хост мог подставить профильный `ModuleDiscovery` без форка |
| **Lifecycle модулей и активация** | `ModuleLifecycle` (`enable`, `disable`, `uninstall`, `upgrade`, `repair`, `status`), `EnableHook`/`DisableHook`/`UpgradeHook`/`PurgeHook`, `RecordsRegistrar`, `ModuleActivationGate` (`check`), internal `TaggedModuleActivationGate` и `AllowAllActivationGate`; CoreX `PackmanRegistrar` оборачивает `ModuleLifecycle` в `GuardedModuleLifecycle` через `beforeResolving` | `FlexCmsModuleActivationGate` (тегируется под `ModuleActivationGate::class`, fail-closed); прикладной слой `packages/extensions` для per-site FSM (C9); CLI-обёртка запуска воркера с контекстом account + actor | 1) Подтвердить, что `ModulesServiceProvider` по умолчанию биндит `ModuleActivationGate` на `TaggedModuleActivationGate` (fail-closed, не `AllowAllActivationGate`). 2) Если в `CoreX\Context`/`CoreX\Audit` нет публичного `#[Api]`-раннера для установки `CurrentWorkScope` + `CurrentActor` в CLI без импорта `CoreX\*\Internal\*`, добавить узкий публичный фасад запуска скоупа |
| **Плагины, слоты, возможности** | `ExtensionPlugin` (`manifest`, `register`), `PluginActivationGate` (`isEnabled`), `Capabilities` (`has`, `require`, `all`), `Extensions` (`contributions`, `resolve`, `handlerKeys`, `handler`, `handlerClass`), `Contributions`, `DeclaredContributions`, `PluginInspector` (`packman:plugins`) | Статические `ExtensionPlugin` у модулей хоста (без I/O): слоты `ContentTypeSlot` (`PickupPointType`), `BlockRendererSlot` (ограниченный рендерер C9), `AdminSurfaceSlot` (UI-позиции), одиночная возможность `OfferSource` в `store` | Подтвердить, что `Packman\Plugins` позволяет компиляцию графа на сборке без активной БД, если `PluginActivationGate` не привязан или работает только на compile/profile уровне |
| **Панели и допуск (Admission)** | `PanelRegistry` (`register`, `replace`, `configure`, `configureAll`, `get`, `isFrozen`), `PanelAdmitter::admit`, `PanelAdmissionGate` (`isMember`, `hasRole`, `childScopesWithRole`, `allowsEntry`), `PanelPlugin`, `PanelCatalogue`, `PanelPolicyResolver`, `PanelFormProjector`, `SubjectChainResolver`; в `AccessServiceProvider` регистрируется `MatrixPanel` | Один хостовый адаптер `FlexCmsPanelAdmissionGate implements PanelAdmissionGate` поверх `packages/sites/{SiteScope,Viewer,Authorize}` + CoreX Access/AzGuard (`scopeType = 'site'`, в Store — также `'store'`); свой `FlexCmsAdminPanelDefinition` (`Builder\PanelProvider`). **Без `corex-panels` и `azguard-filament`** | Проверить в P1 поведение `CoreX\Access\Access\Internal\MatrixPanel`: если он безусловно добавляет маршруты или панель в `PanelRegistry`/Filament, добавить в `corex-access.php` опцию отключения авто-регистрации UI `MatrixPanel` (не выносить `DepartmentsRegistrar` в MVP — зафиксировать как стоимость пакета по C1) |
| **Поверхность Filament 5** | `FilamentPanelPlugin extends Filament\Contracts\Plugin` (`getGuardPanel`, `isEnforced`, `getExclude`, `getAbilities`), `FilamentSurfaceGate` (`authorizeResource`, `authorizeRelationManager`, `authorizePage`, `authorizeWidget`, `scopeVisibleQuery`, `beforeGate`, `resolveRelationAbility`, `canExport`) | `FlexCmsFilamentPlugin implements FilamentPanelPlugin` (`isEnforced() === true`); `FlexCmsFilamentSurfaceGate implements FilamentSurfaceGate` (проверка активности модуля + C2 + обязательный `site_id` scope в `scopeVisibleQuery`); хостовый `AdminPanelProvider` с проекцией меню и переключателем сайтов | Подтвердить в P1, что `packman/filament` сам связывает `FilamentSurfaceGate` с видимостью навигации и `getEloquentQuery` в Filament 5 без зависимости от `corex-panels` и `azguard-filament` |
| **Купленный блок C9 (`pickup.terms`)** | Используются только существующие `ModuleDefinition`, `ModuleLifecycle::status/enable`, `ModuleActivationGate`, `Extensions::handler` | **Целиком в хосте** (`packages/extensions` + прединсталлированный модуль-обработчик декларативных блоков + интеграция с `packages/publication` и `packages/sites`): FSM `requested..disabled`, lease 60 с / продление 20 с + fencing, хранилище по digest, валидатор ограниченной схемы, резервный вид (fallback) | **Ноль изменений в CoreX/Packman.** Домен C9 и per-site data-пакеты не выносятся в core |

> **Почему не выносим в core:** `SiteScope`, профили `cms`/`store`, бизнес-правила публикации C4, хранение data-пакетов по digest и резервный вид C9 — это специфика продукта FlexCMS. CoreX остаётся tenant-уровнем (`ContextScopeInterface` = один account в коробке), а Packman — нейтральным механизмом модулей, слотов, панелей и enforcement-хуков Filament.

---

## 2. Состав хостового моста и каталог классов и методов

Чтобы бизнес-пакеты из C1 (`sites`, `content`, `publication`, `media-publication`, `studio-pickup`, `storefront`, `delivery`, `extensions`) не зависели от Filament и деталей Packman, вся интеграционная склейка выделяется в один тонкий хостовый пакет **`packages/platform-bridge`** (внутри дерева хоста, не публикуется как часть CoreX/Packman).

### 2.1. Каталог фактических контрактов Upstream (`[Существует · Upstream]`)

| Класс / интерфейс | Вид | Фактические методы (проверено по коду) | Роль в интеграции FlexCMS |
|---|---|---|---|
| `Packman\Modules\Contracts\Definition\ModuleDefinition` | `SPI:Implement` | `manifest(): ModuleManifest` | Базовый класс для `SitesModule`, `ContentModule`, `PublicationModule`, `ExtensionsModule`, `DeclarativeBlocksModule`, `StorefrontModule` |
| `Packman\Modules\Data\Lifecycle\ModuleManifest` | Data | Подтверждено в `MediaModule`: `make()`, `title()`, `description()`, `tablePrefix()` | Декларация модуля (прочие методы проверять по upstream в P1) |
| `Packman\Modules\Contracts\Definition\ModuleDiscovery` | `SPI:Implement` | `DEFAULT_PACKAGE_TYPES`, `DEFAULT_EXTRA_KEYS`, `discover(): array` | Точка перехвата discovery для фильтрации по профилю (`cms`/`store`) и запрета непроверенных пакетов |
| `Packman\Modules\Contracts\Definition\ModuleRegistrar` | `SPI:Implement` | `register(string ...$providers): void`, `registered(): array` | Аддитивная регистрация дочерних провайдеров (не умеет `unregister`) |
| `Packman\Modules\Contracts\Registry\ModuleRegistry` | `SPI:Call` | `all()`, `get(string $name)`, `active(ContextScopeInterface $ctx)`, `isActive(string $name, ContextScopeInterface $ctx)`, `compiled(): CompiledRegistry` | Горячий путь чтения скомпилированного реестра (0 FS, 0 SQL на прогретом пути) |
| `Packman\Modules\Contracts\Lifecycle\ModuleLifecycle` | `SPI:Implement` (в CoreX обёрнут в `GuardedModuleLifecycle`) | `enable(string $module, string $edition = 'standard', bool $cascade = false)`, `disable(string $module, DisableReason $reason, bool $cascade = false)`, `uninstall(string $module, bool $keepData = true)`, `upgrade(string $module)`, `repair(string $module)`, `status(string $module): ModuleStatus` | FSM модуля на уровне account/БД. Хост только вызывает через CoreX-декоратор, не перебивает биндинг |
| `Packman\Modules\Contracts\Lifecycle\ModuleActivationGate` | `SPI:Implement` | `check(ContextScopeInterface $ctx, string $module, string $edition): ModuleActivationDecision` | Политика разрешения **новой** активации модуля; `ModuleActivationDecision::allow()`, `deny()`, `->allowed` |
| `Packman\Modules\Contracts\Lifecycle\{EnableHook,DisableHook,UpgradeHook,PurgeHook}` | `SPI:Implement` | `__invoke(ModuleRuntimeContext $ctx): void` | Идемпотентные хуки модулей; `DisableHook` не трогает данные |
| `Packman\Modules\Contracts\Lifecycle\RecordsRegistrar` | `SPI:Implement` | `claim(string $module, string $recordType, string $reference, array $meta = [])`, `release(string $module, string $recordType, string $reference)` | Реестр владения логическими объектами (`mod_records`) для безопасного purge |
| `Packman\Extensions\Contracts\Persistence\WithSchema` (+ `OwnsSchema`) | Facet | Подтверждено в `MediaModule`: `tablePrefix(): string`, `schemaSetProviders(): array` | Привязка префикса таблиц и `SchemaSetProvider` модуля |
| `Packman\Plugins\Contracts\Registry\ExtensionPlugin` | `SPI:Implement` | `manifest(): PluginManifest`, `register(PluginRegistrar $registrar): void` | Чисто декларативные вклады модулей (0 I/O, конструктор без аргументов при discovery) |
| `Packman\Plugins\Contracts\Registry\PluginActivationGate` | `SPI:Implement` | `isEnabled(string $pluginId): bool` | Только код-уровень/глобальный флаг без `ContextScopeInterface` и без `SiteScope` (не для C9!) |
| `Packman\Plugins\Contracts\Contributions\Capabilities` | `API` | `has(string $contract)`, `require(string $contract)`, `all(string $contract)` | Строго один провайдер (`OfferSource` в Store); проверка наличия возможности |
| `Packman\Plugins\Contracts\Contributions\Extensions` | `API` | `contributions(string $slot)`, `resolve(string $slot)`, `handlerKeys(string $slot)`, `handler(string $slot, string $key)`, `handlerClass(string $slot, string $key)` | Закрытые типизированные слоты: типы полей (`PickupPointType`), ограниченные рендереры C9, UI-поверхности |
| `Packman\Plugins\Contracts\Contributions\Contributions` | `API` | `get(string $kind, string $key, string $interface)`, `has(string $kind, string $key)`, `keys(string $kind)` | Индексированные вклады по `(kind, key)` |
| `Packman\Plugins\Contracts\Registry\PluginInspector` | `API` | `describe()`, `slots()`, `slotContributions()`, `disabledIds()`, `facetsOf(string $pluginId)` | Дамп графа плагинов в артефакты выпуска C1 (`packman:plugins`) |
| `Packman\Panels\Contracts\Registry\PanelRegistry` | `API` | `get`, `find`, `all`, `forModel`, `defaultFor`, `register`, `replace`, `configure`, `configureAll`, `isFrozen` | Реестр панелей: запись строго до booted, чтение строго после booted |
| `Packman\Panels\Contracts\Admission\PanelAdmitter` | `API` | `admit(Panel $panel, object $subject, ContextScopeInterface $tenant, ?string $scopeType = null, ?string $scopeId = null): ?AdmissionResult` | Единый вход проверки допуска пользователя в панель и дочерний скоуп |
| `Packman\Panels\Contracts\Admission\PanelAdmissionGate` | `SPI:Implement` | `isMember`, `hasRole`, `childScopesWithRole`, `allowsEntry` | Хостовый адаптер проверки членства, ролей и дочерних скоупов (`site`, `store`) |
| `Packman\Filament\Contracts\FilamentPanelPlugin` | `SPI:Implement` | `getGuardPanel(): ?string`, `isEnforced(): bool`, `getExclude(): array`, `getAbilities(): array` (+ `Filament\Contracts\Plugin`) | Связывает Filament Panel с Packman Panel в enforced-режиме |
| `Packman\Filament\Contracts\FilamentSurfaceGate` | `SPI:Implement` | `authorizeResource`, `authorizeRelationManager`, `authorizePage`, `authorizeWidget`, `scopeVisibleQuery`, `beforeGate`, `resolveRelationAbility`, `canExport` | Единая точка enforcement на поверхностях Filament без `corex-panels`/`azguard-filament` |
| `CoreX\CoreServiceProvider` | Provider | `register()`, `boot()`; регистрирует 14 регистраторов + `PackmanServiceProvider`, `SchemaServiceProvider`, `ModulesServiceProvider` | Ядро платформы; запускает `PackmanRegistrar` до регистрации `ModulesServiceProvider` |
| `CoreX\Foundation\Laravel\PackmanRegistrar` | `PackageRegistrar` | `register(Application $app)`; декорирует `ModuleLifecycle` через `beforeResolving`, биндит `ContextResolverInterface`, `ActorResolverInterface`, `FeatureFlagsInterface`, `LifecyclePlans`, `ReferenceAdmission`, `ProviderRemovalGate` | Связка CoreX ↔ Packman; нельзя перебивать её биндинги в хосте |
| `CoreX\Access\AccessServiceProvider` | Provider | Регистрирует `AzGuardServiceProvider`, `MatrixPanel`, тегирует `AccessSchemaSets` | Доступ и матрица прав |
| `CoreX\Media\MediaServiceProvider` + `MediaModule` | Provider + Module | Регистрирует `Vaulter*`, тегирует `MediaSchemaSets`, вешает `ConvertMedia`/`PurgeMedia` на `WorkQueueHandlers::tenant(...)` | Эталонный образец оформления модулей с `WithSchema` |

### 2.2. Каталог предлагаемых классов хоста (`[Проект · Хост]`)

| Пакет (хост) | Класс / интерфейс | Назначение и связи |
|---|---|---|
| `packages/platform-bridge` | `FlexCms\Bridge\Boot\ProfileBootPlan` | Явный детерминированный список провайдеров, разрешённых ключей модулей и `SchemaSetProvider` для профиля (`cms` или `store`). Загружается до старта модулей |
| `packages/platform-bridge` | `FlexCms\Bridge\Discovery\ProfiledModuleDiscovery` (`implements ModuleDiscovery`) | Декоратор/реализация `ModuleDiscovery`: читает только разрешённые профилем `ModuleDefinition`, проверяет отсутствие коллизий (ключ, префикс таблиц, переходы из `cms` в `store`) |
| `packages/platform-bridge` | `FlexCms\Bridge\Lifecycle\FlexCmsModuleActivationGate` (`implements ModuleActivationGate`) | Тегируется под `ModuleActivationGate::class`. Проверяет допустимость **новой** активации модуля по профилю, manifest-политике и (если применимо) локальному доверенному grant; при отсутствии политики возвращает `deny` |
| `packages/platform-bridge` | `FlexCms\Bridge\Lifecycle\AccountContextRunner` | Инициализирует контекст одного коробoчного account (`CurrentWorkScope`) и системного/инициирующего актора для CLI-команд и воркера C9 перед вызовом `ModuleLifecycle` |
| `packages/platform-bridge` | `FlexCms\Bridge\Panels\FlexCmsAdminPanelProvider` (`extends Packman\Panels\Builder\PanelProvider`) | Декларирует Packman-панель `flexcms-admin` (роли/права входа, дочерний скоуп `site`, опционально `store` в профиле Store) |
| `packages/platform-bridge` | `FlexCms\Bridge\Panels\FlexCmsPanelAdmissionGate` (`implements PanelAdmissionGate`) | Реализует `isMember`, `hasRole`, `childScopesWithRole`, `allowsEntry` через `packages/sites/src/Authorize` и CoreX Access/AzGuard |
| `packages/platform-bridge` | `FlexCms\Bridge\Filament\FlexCmsFilamentPlugin` (`implements FilamentPanelPlugin`) | Возвращает `getGuardPanel() => 'flexcms-admin'`, `isEnforced() => true`, исключения (`MatrixPanel` и др., если требуется), список `getAbilities()`, проецирует `AdminSurfaceSlot` в Filament `Panel` |
| `packages/platform-bridge` | `FlexCms\Bridge\Filament\FlexCmsFilamentSurfaceGate` (`implements FilamentSurfaceGate`) | Реализует все 8 методов `FilamentSurfaceGate`: проверяет `ModuleRegistry::isActive`, активный `SiteScope`, C2 `Authorize`, принудительный `where('site_id', ...)` в `scopeVisibleQuery`, fail-closed `beforeGate` и `canExport` |
| `packages/platform-bridge` | `FlexCms\Bridge\Contracts\AdminSurfaceContribution` (слот для `Extensions`) | Типизированная декларация UI-вклада модуля: владелец (`moduleKey`), Filament Resources/Pages/Widgets, группа и порядок меню, карта `surfaceClass => requiredPermission`, стратегия скоупинга запроса (`SiteScopedQueryStrategy`) |
| `packages/platform-bridge` | `FlexCms\Bridge\Contracts\BlockRenderer` (слот для `Extensions`) | Ограниченный рендерер для декларативных блоков (`key()`, `supportedSchemaVersion()`, `validateDefinition()`, `render(BlockData, RenderContext): SafeViewModel`, `renderFallback(...)`) |
| `packages/platform-bridge` | `FlexCms\Bridge\Contracts\FieldTypeDescriptor` (слот для `Extensions`) | Слот для студийных типов полей/пунктов (`packages/studio-pickup/src/Types/PickupPointType`) |
| `packages/extensions` | `FlexCms\Extensions\DeclarativeBlocksModule` (`extends ModuleDefinition` + `ExtensionPlugin`) | Предустановленный в образе хоста модуль-обработчик декларативных блоков. **Без миграций в W1**, регистрирует ограниченный рендерер (`declarative-block-v1`) в слоте `BlockRenderer` |
| `packages/extensions` | `FlexCms\Extensions\PackageRegistry` (или чтение состояния пакетов) | Читает per-site статус пакета (`enabled` / `disabled` / `revoked`), digest и fallback-метаданные **выше кэша** на каждом рендере/редактировании |
| `packages/extensions` | `RequestInstall`, `ApplyPackage`, `DisablePackage` (из C1) | Команды FSM C9 (каждая — один класс с `handle`, владелец своей транзакции) |
| `packages/sites` | `ResolveSite`, `SiteScope`, `Viewer`, `Authorize` (из C1) | Определение сайта, иммутабельный контекст сайта и единая серверная проверка C2 поверх CoreX Access/AzGuard |

### 2.3. Фрагменты проектных сигнатур (`[Проект · Хост]`)

Все реализуемые методы интерфейсов строго соответствуют фактическим сигнатурам upstream:

```php
<?php
// [Проект · Хост] packages/platform-bridge/src/Contracts/AdminSurfaceContribution.php
declare(strict_types=1);

namespace FlexCms\Bridge\Contracts;

use Filament\Pages\Page;
use Filament\Resources\Resource as FilamentResource;
use Filament\Widgets\Widget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Слот в Packman\Plugins (Extensions::resolve(AdminSurfaceContribution::class)).
 * Декларируется модулями в ExtensionPlugin::register() без I/O.
 */
interface AdminSurfaceContribution
{
    public function moduleKey(): string;

    public function navigationGroup(): string;

    public function navigationSort(): int;

    /** @return list<class-string<FilamentResource>> */
    public function resources(): array;

    /** @return list<class-string<Page>> */
    public function pages(): array;

    /** @return list<class-string<Widget>> */
    public function widgets(): array;

    /**
     * Явная карта: класс поверхности (Resource/Page/Widget) -> базовый ключ права C2.
     * Отсутствие записи в enforced-панели трактуется как отказ (fail-closed).
     *
     * @return array<class-string, string>
     */
    public function surfacePermissions(): array;

    /**
     * Ограничение выборки ресурса текущим SiteScope (или StoreScope в профиле store).
     *
     * @template TModel of Model
     * @param  class-string<FilamentResource>  $resource
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public function scopeResourceQuery(string $resource, Builder $query, string $siteId): Builder;
}
```

```php
<?php
// [Проект · Хост] packages/platform-bridge/src/Lifecycle/FlexCmsModuleActivationGate.php
declare(strict_types=1);

namespace FlexCms\Bridge\Lifecycle;

use FlexCms\Bridge\Boot\ProfileBootPlan;
use Override;
use Packman\Context\Contracts\ContextScopeInterface;
use Packman\Modules\Contracts\Lifecycle\ModuleActivationGate;
use Packman\Modules\Data\Lifecycle\ModuleActivationDecision;

/**
 * Тегируется через $app->tag([FlexCmsModuleActivationGate::class], ModuleActivationGate::class).
 * Не заменяет TaggedModuleActivationGate напрямую и не зависит от Internal-классов Packman.
 */
final readonly class FlexCmsModuleActivationGate implements ModuleActivationGate
{
    public function __construct(
        private ProfileBootPlan $bootPlan,
        private ActivationPolicyStore $policyStore,
    ) {}

    #[Override]
    public function check(ContextScopeInterface $ctx, string $module, string $edition): ModuleActivationDecision
    {
        if (! $this->bootPlan->allowsModule($module)) {
            return ModuleActivationDecision::deny('module_not_in_profile');
        }

        // Проверяем только локальную/подписанную политику активации;
        // отсутствие политики всегда даёт deny (fail-closed на НОВОЙ активации).
        $verdict = $this->policyStore->evaluateNewActivation($ctx->id(), $module, $edition);

        if ($verdict === null) {
            return ModuleActivationDecision::deny('activation_policy_missing');
        }

        return $verdict->isAllowed()
            ? ModuleActivationDecision::allow()
            : ModuleActivationDecision::deny($verdict->reasonCode());
    }
}
```
*(Примечание к проверке P1: вызов метода получения ID у `ContextScopeInterface` сверить по фактическому интерфейсу `Packman\Context\Contracts\ContextScopeInterface` — в комментарии к `PanelAdmissionGate` подтверждено наличие гарантированного ID, но точное имя метода в исходниках выше не приведено.)*

```php
<?php
// [Проект · Хост] packages/platform-bridge/src/Filament/FlexCmsFilamentSurfaceGate.php
declare(strict_types=1);

namespace FlexCms\Bridge\Filament;

use Closure;
use Filament\Pages\Page;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Resources\Resource as FilamentResource;
use Filament\Widgets\Widget;
use FlexCms\Bridge\Contracts\AdminSurfaceContribution;
use FlexCms\Sites\Authorize;
use FlexCms\Sites\SiteScope;
use FlexCms\Sites\Viewer;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Override;
use Packman\Context\Contracts\ContextResolverInterface;
use Packman\Filament\Contracts\FilamentPanelPlugin;
use Packman\Filament\Contracts\FilamentSurfaceGate;
use Packman\Modules\Contracts\Registry\ModuleRegistry;
use Packman\Plugins\Contracts\Contributions\Extensions;
use UnitEnum;

final readonly class FlexCmsFilamentSurfaceGate implements FilamentSurfaceGate
{
    public function __construct(
        private ModuleRegistry $modules,
        private ContextResolverInterface $contexts,
        private Extensions $extensions,
        private SiteScope $siteScope,
        private Viewer $viewer,
        private Authorize $authorize,
    ) {}

    #[Override]
    public function authorizeResource(
        string $resource,
        string|UnitEnum $action,
        ?Model $record,
        FilamentPanelPlugin $plugin,
    ): Response {
        // 1. Найти владельца ресурса в скомпилированном слоте AdminSurfaceContribution.
        //    Если владелец не найден и $plugin->isEnforced() -> Response::deny('unmapped_surface').
        // 2. Проверить $this->modules->isActive($owner->moduleKey(), $tenantCtx).
        // 3. Проверить принадлежность $record текущему $this->siteScope (если $record !== null).
        // 4. Вызвать $this->authorize->allows($this->viewer, $this->siteScope, $permission, $action, $record).
        return $this->authorizeOwnedSurface($resource, $action, $record, $plugin);
    }

    #[Override]
    public function authorizeRelationManager(
        string $relationManager,
        string|UnitEnum $action,
        ?Model $record,
        FilamentPanelPlugin $plugin,
        ?Closure $otherwise = null,
    ): Response { /* делегирует владельцу ресурса + $this->resolveRelationAbility(...) */ }

    #[Override]
    public function authorizePage(
        string $page,
        FilamentPanelPlugin $plugin,
        ?Closure $otherwise = null,
    ): Response { /* проверка модуля + SiteScope + C2 права доступа к Page; НЕ заменяет проверку Action-команд! */ }

    #[Override]
    public function authorizeWidget(
        string $widget,
        FilamentPanelPlugin $plugin,
        ?Closure $otherwise = null,
    ): Response { /* проверка модуля + SiteScope + C2 права виджета */ }

    #[Override]
    public function scopeVisibleQuery(
        string $resource,
        Builder $query,
        FilamentPanelPlugin $plugin,
    ): Builder {
        // Обязательный tenant/site срез. Если владелец не объявил стратегию и панель enforced —
        // возвращаем пустой запрос (fail-closed: whereRaw('1 = 0')) либо бросаем исключение конфигурации.
        return $this->applySiteScope($resource, $query, $plugin);
    }

    #[Override]
    public function beforeGate(
        ?object $user,
        string $ability,
        array $arguments,
        FilamentPanelPlugin $plugin,
    ): ?bool {
        // Никогда не возвращать безусловный true!
        // Для неописанных способностей в enforced-панели — false; для описанных — null (передать в authorize*).
        return null;
    }

    #[Override]
    public function resolveRelationAbility(
        string $relationManager,
        FilamentPanelPlugin $plugin,
    ): ?string { return null; }

    #[Override]
    public function canExport(FilamentPanelPlugin $plugin): bool
    {
        // В enforced-панели экспорт разрешён только при наличии явного права C2 и первичного режима чтения.
        return false;
    }
}
```

```php
<?php
// [Проект · Хост] packages/platform-bridge/src/Contracts/BlockRenderer.php
declare(strict_types=1);

namespace FlexCms\Bridge\Contracts;

/**
 * Слот Packman\Plugins (Extensions::handler(BlockRenderer::class, $rendererKey)).
 * Купленный пакет C9 ссылается ТОЛЬКО на ключ заранее поставленного рендерера.
 */
interface BlockRenderer
{
    public function key(): string;

    public function supportsSchemaVersion(string $version): bool;

    /** Проверяет декларативную схему и запрет HTML/CSS/JS/PHP/URL/путей/SQL. */
    public function validateDefinition(array $definition): ValidationResult;

    /** Детерминированный безопасный рендер по зафиксированному digest и данным блока. */
    public function render(array $definition, array $inputValues, string $locale): SafeBlockView;

    /** Резервный вид C9 при отключении или отзыве пакета (без чтения черновиков). */
    public function renderFallback(array $fallbackMeta, string $locale): SafeBlockView;
}
```

---

## 3. Точная интеграция по пяти контурам

### 3.1. Discovery, компиляция и явный план загрузки (`cms` vs `store`)

1. **Отключение неконтролируемого auto-discovery Laravel.**
   В `profiles/cms/composer.json` и `profiles/store/composer.json` в `extra.laravel.dont-discover` включается `["*"]` (либо явное отключение всех не-framework пакетов), а список провайдеров фиксируется в `bootstrap/providers.php` профиля через `ProfileBootPlan`.
2. **Точный порядок регистрации провайдеров (критично для CoreX/Packman):**
   1. Framework providers (Laravel 13, Livewire 4, Filament 5 core).
   2. `CoreX\CoreServiceProvider` — запускает свои 14 регистраторов (включая `PackmanRegistrar`, который вешает `beforeResolving` на `ModuleLifecycle`), а затем регистрирует `PackmanServiceProvider`, `SchemaServiceProvider`, `ModulesServiceProvider`.
   3. `CoreX\Access\AccessServiceProvider` (подтягивает `AzGuardServiceProvider` и `MatrixPanel`) и `CoreX\Media\MediaServiceProvider` (подтягивает `VaulterServiceProvider`, `VaulterMediaServiceProvider`, `MediaSchemaSets`).
   4. Провайдеры остальных пакетов Packman, **которые `CoreServiceProvider` не регистрирует сам**: `Packman\Panels`, `Packman\Plugins`, `Packman\Filament`.
   5. `PlatformBridgeServiceProvider` (хост):
      - биндит `ModuleDiscovery` -> `ProfiledModuleDiscovery`;
      - тегирует `FlexCmsModuleActivationGate::class` в `ModuleActivationGate::class`;
      - биндит `PanelAdmissionGate` -> `FlexCmsPanelAdmissionGate`;
      - биндит `FilamentSurfaceGate` -> `FlexCmsFilamentSurfaceGate`;
      - регистрирует в `PanelRegistry::register(FlexCmsAdminPanelProvider::class)` (строго до события `booted`!).
   6. Провайдеры модулей хоста из `ProfileBootPlan`:
      - **Общие для `cms` и `store`**: `Sites`, `Content`, `Publication`, `MediaPublication`, `StudioPickup`, `Delivery`, `Extensions` (включая `DeclarativeBlocksModule`).
      - **Только в `store`**: провайдеры выбранного подмножества Commerz (`core`, `catalog`, `pricing`, `inventory`, `shipping`, `sales`) и `StorefrontServiceProvider`.
   7. `AdminFilamentPanelProvider` (хостовый Filament `PanelProvider`, подключающий `FlexCmsFilamentPlugin`).
3. **Проекция контракта модуля на этапе сборки (C1).**
   - На этапе сборки кандидата (`profiles/{cms,store}`) выполняется `ProfiledModuleDiscovery::discover()` + валидатор графа (проверка уникальности ключа, версии, `tablePrefix()`, ID `SchemaSet`, маршрутов, отсутствия циклов, отсутствия зависимости базовых модулей на `store`, строго одного провайдера `OfferSource` в `store` через `Capabilities`).
   - Выполняется `modules:compile` (Packman Modules) и дамп `packman:plugins` (`PluginInspector::describe()`, `slots()`, `slotContributions()`, `disabledIds()`).
   - Скомпилированный реестр, lock, `installed.json`, список провайдеров, `SchemaSet`, маршруты, digest'ы JS/CSS и профиль архивируются как артефакты выпуска `N` и сверяются с `N−1`.
4. **Изоляция `Departments` и `MatrixPanel`:**
   - `DepartmentsRegistrar` из `CoreX\CoreServiceProvider` не экспонирует UI и маршруты; наличие его таблиц фиксируется в реестре стоимости пакета C1.
   - `MatrixPanel` из `CoreX\Access\AccessServiceProvider` проверяется в P1: если он попадает в `PanelRegistry` или маршруты, он либо исключается конфигом upstream, либо блокируется в `FlexCmsFilamentPlugin::getExclude()` и `FlexCmsPanelAdmissionGate` (возвращает `false` для любых субъектов в MVP).

### 3.2. Жизненный цикл (Lifecycle): три раздельных автомата

В FlexCMS действуют **три разных жизненных цикла**, которые нельзя схлопывать в один:

| Автомат | Уровень владения | Состояния / фазы | Кто управляет | Инвариант |
|---|---|---|---|---|
| **1. Загрузка процесса (Boot)** | Процесс PHP (FPM / CLI) | `register -> boot -> booted (freeze)` | Laravel + `ProfileBootPlan` + `ModuleRegistrar` + `PanelRegistry` + `Packman\Plugins` | Регистрация провайдеров **аддитивна** (`ModuleRegistrar` не имеет `unregister`). `PanelRegistry` замораживается на `booted` (`isFrozen() === true`). Граф плагинов иммутабелен |
| **2. Lifecycle модуля Packman** | Установка / Account (БД `mod_modules`, `mod_records`) | `available -> enabled -> disabled -> archived \| purged` (+ `repair` из `purged`) | `ModuleLifecycle` (в обёртке CoreX `GuardedModuleLifecycle`) + `ModuleActivationGate` | Управляет кодовыми модулями и их схемами/хуками (`EnableHook`/`DisableHook`). Не знает о `SiteScope` и не удаляет данные при `disable()` |
| **3. Lifecycle data-пакета C9** | Сайт (`SiteScope`) внутри установки | `requested -> claimed -> verified -> prepared -> enabled -> [published: выводится] -> disabled` | `packages/extensions` (`RequestInstall`, `ApplyPackage`, `DisablePackage`) + `packages/publication` | Управляет подписанным data-пакетом (`pickup.terms`). Выделен из кода; мгновенный отзыв выше кэша; `published` не хранится флагом, а выводится из активного поколения публикации и экземпляров |

**Стык между Автоматом 2 и Автоматом 3 (переход `prepared -> enabled` в C9):**
- Воркер `ApplyPackage` под хостовой блокировкой проверяет fencing-номер аренды и актуальность прав инициатора.
- Проверяет `ModuleLifecycle::status('flexcms/declarative-blocks')`:
  - Если модуль-обработчик ещё не `enabled` (первое использование в установке): вызывается `ModuleLifecycle::enable('flexcms/declarative-blocks', edition: 'standard', cascade: false)`. Внутри Packman + CoreX сработает `TaggedModuleActivationGate` -> наш `FlexCmsModuleActivationGate`. Любой `deny` или отсутствующая политика (`activation_gate_unconfigured`) откатывает и останавливает переход!
  - Если модуль-обработчик уже `enabled`: повторный `enable()` не нужен (и не создаёт миграций).
- Только после подтверждения статуса `enabled` у обработчика воркер отдельно фиксирует разрешение конкретного data-пакета (`pickup.terms`, `digest`) для конкретного `SiteScope`.
- При отключении пакета (`DisablePackage`) на сайте `Site A` **`ModuleLifecycle::disable()` для `flexcms/declarative-blocks` НЕ вызывается**, если есть другие сайты/пакеты (и по умолчанию в MVP обработчик остаётся доступной платформенной возможностью без риска уронить соседние сайты).

### 3.3. Меню, навигация и проекция в Filament 5 (без `corex-panels` и `azguard-filament`)

1. **Единый источник описания поверхностей.**
   Каждый модуль хоста (и `Storefront` в профиле `store`) реализует `ExtensionPlugin::register()` (без I/O!) и вкладывает в слот `AdminSurfaceContribution` свои Resources, Pages, Widgets, группу меню, порядок сортировки, карту прав и стратегию `scopeResourceQuery`.
2. **Регистрация в Filament Panel при сборке/загрузке.**
   `FlexCmsFilamentPlugin` (подключённый к хостовому `AdminFilamentPanelProvider`) в `register(Panel $panel)` читает `Extensions::resolve(AdminSurfaceContribution::class)` и регистрирует в Filament:
   - `resources`, `pages`, `widgets` (за вычетом `getExclude()`),
   - фиксированный порядок `navigationGroups` по `navigationSort()`.
   Поскольку `Storefront` физически отсутствует в `profiles/cms`, его вклады вообще не попадают в граф `Extensions` и не появляются в CMS-панели.
3. **Динамическая видимость меню и переключатель сайтов в рантайме.**
   - Верхний контекст админки — текущий `SiteScope` (выбранный из списка `PanelAdmissionGate::childScopesWithRole($panel, $user, $tenant, 'site')`).
   - Видимость каждого пункта меню определяется одновременно двумя факторами:
     1. Активен ли владеющий модуль в `ModuleRegistry::isActive($moduleKey, $tenantCtx)` (при смене статуса без перезапуска воркера пункт и маршрут сразу закрываются).
     2. Возвращает ли `FlexCmsFilamentSurfaceGate::authorizeResource/authorizePage/authorizeWidget` разрешение для `(Viewer, SiteScope)`.
   - Для блока C9 (`pickup.terms`) отдельного пункта «ресурс pickup.terms» в главном меню нет: он появляется **внутри ограниченного редактора контента** только для тех сайтов, где `PackageRegistry` возвращает активный grant пакета, и в разделе «Дополнения» (`ExtensionsPage`), защищённом отдельным правом C2.

### 3.4. Политики и сквозная авторизация (C2 + Packman + Filament + CoreX Access/AzGuard)

Авторизация строится как **четыре непересекающихся, взаимно страхующих рубежа**:

| Рубеж | Контракт / точка входа | Что проверяет | Поведение при отказе / ошибке |
|---|---|---|---|
| **1. Вход в панель (Panel Admission)** | `PanelAdmitter::admit()` -> `FlexCmsPanelAdmissionGate` | Членство в account (`isMember`), роль на `scopeType='site'` (`hasRole`), список доступных сайтов (`childScopesWithRole`), право входа (`allowsEntry`) через CoreX Access/AzGuard | Отказ до рендера Filament (`null` / 403); запрет доступа к чужому сайту |
| **2. Поверхность и выборка Filament** | `FlexCmsFilamentSurfaceGate` (`isEnforced() === true`) | `ModuleRegistry::isActive()` + C2 `Authorize` на ресурс/страницу/виджет/relation + принудительный `scopeVisibleQuery` по `site_id` (и `store_id` в Store) + `canExport` | `Response::deny(...)`; пустая/блокированная выборка при отсутствии стратегии скоупинга; запрет unmapped-способностей в `beforeGate` |
| **3. Команды записи и кастомные Action (C2)** | `SaveDraft::handle`, `Publish::handle`, `RequestInstall::handle`, `DisablePackage::handle`, `PlaceOrder::handle` | Повторная серверная проверка `Authorize` на `(Viewer, SiteScope, action, target)`, проверка ожидаемой версии состояния, idempotency key / fingerprint (C9) | Доменный отказ (`ProblemDefinitions`), транзакция не открывается / откатывается |
| **4. Активация модуля (C9 / Lifecycle)** | `ModuleActivationGate::check` -> `FlexCmsModuleActivationGate` (через `TaggedModuleActivationGate`) | Разрешён ли модуль в профиле + наличие валидной политики для **новой** активации | `ModuleActivationDecision::deny(...)`; отсутствие политики останавливает **новую** активацию, но **не отзывает** ранее выданные права при недоступности портала |

> **Публичный вход (гость):** запросы чтения опубликованных страниц (`ResolvePage`), витрины (`ListOffers`) и подписанных изображений (`ReadGrantedImage`) идут через **отдельный публичный HTTP-контур** без middleware Filament/закрытого транспорта и без `PanelAdmitter`. Они опираются на `ResolveSite` -> `SiteScope`, активное поколение публикации `pub_heads`, подписанный media-grant и проверку статуса пакета C9 выше кэша.

### 3.5. Купленный декларативный блок (`pickup.terms`, C9)

1. **Четыре несмешиваемых класса поставки:**
   - Тема, библиотека Composer и исполняемый PHP-модуль (как `studio-pickup` с `PickupPointType`) идут **только** через C1/C10 (пересборка выпуска, подпись, новый `current`).
   - Купленный блок `pickup.terms` (C9) — **четвёртый класс**: подписанный data-пакет (схема полей, допустимые значения, текстовые ресурсы, метаданные fallback, ссылка на ключ `declarative-block-v1`). Запрещены HTML, шаблоны, CSS, JS, PHP, сетевые URL, пути ФС, SQL, миграции, обработчики, новые права.
2. **Опора на предустановленный обработчик Packman:**
   - В образе приложения заранее поставлен `DeclarativeBlocksModule` (`ModuleDefinition` + `ExtensionPlugin`), вкладывающий `DeclarativeBlockV1Renderer` в слот `BlockRenderer` (`Extensions::handler(BlockRenderer::class, 'declarative-block-v1')`).
   - У `DeclarativeBlocksModule` **нет миграций в W1** и нет встроенного содержимого/схемы `pickup.terms`.
3. **Пошаговая механика переходов и отказоустойчивости:**
   - **`requested`** (веб-процесс, Filament): кнопка «Установить» вызывает `RequestInstall::handle`. Сервер проверяет C2, создаёт запись намерения с уникальностью `(installation_id, site_id, action, package_key)`, ожидаемой версией состояния, `command_id` и отпечатком. Веб-процесс **не трогает** `releases`, `current`, `vendor`, каталог доверия и не запускает `ModuleLifecycle`.
   - **`requested -> claimed`** (отдельный непривилегированный CLI-воркер из планировщика): `ApplyPackage::handle` захватывает строку с арендой (`lease 60 с`, продление каждые `20 с` по часам БД, инкремент монотонного номера владельца / fencing token).
   - **`claimed -> verified`**: повторная проверка прав инициатора, области `SiteScope`, подписей пакета и grant, совместимости версии хоста и существования ключа рендерера в `Extensions::handlerKeys(BlockRenderer::class)`, отсутствие коллизий ключей блоков, строгая валидация декларативной схемы (`BlockRenderer::validateDefinition`). Источник — только разрешённый каталог или подписанный локальный кэш.
   - **`verified -> prepared`**: атомарная запись артефакта по digest в закрытое хранилище данных (не `vendor`!), верификация digest, сборка ограниченного дескриптора. Незавершённые временные объекты удаляются; готовый объект с тем же digest переиспользуется. Прежняя версия остаётся рабочей.
   - **`prepared -> enabled`**:
     1. Под блокировкой хоста проверяются fencing-номер аренды и актуальность прав.
     2. Через `AccountContextRunner` открывается контекст account + actor, читается `ModuleLifecycle::status('flexcms/declarative-blocks')`.
     3. Если модуль-обработчик не `enabled` — вызывается `ModuleLifecycle::enable('flexcms/declarative-blocks', 'standard', cascade: false)` (проходит через `GuardedModuleLifecycle` и `FlexCmsModuleActivationGate`; `null`/отказ прерывает переход; миграции в W1 не создаются).
     4. Отдельной транзакцией записывается разрешение `(site_id, package_key, digest)` в реестр пакетов хоста. Наличие `enabled` у обработчика само по себе блок сайту не открывает.
   - **`enabled -> published` (выводимое состояние)**: установка **не меняет** `pub_heads`. Редактор добавляет экземпляр блока в черновик (`SaveDraft`), выпускающий подтверждает публикацию (`PreparePublication` -> `Publish`, C4), фиксируя `digest` пакета в поколении. Состояние `published` вычисляется запросом по активному поколению и экземплярам, а не дублируется флагом установки. При потере прав редактора неподтверждённая публикация останавливается.
   - **`published -> disabled` (и отзыв)**:
     - При отключении администратором `DisablePackage::handle` проверяет отдельное право C2, выставляет запрет использования для `(site_id, package_key)` **выше кэша** и запрашивает у `packages/publication` ограниченный переход на резервный вид (C4) **только для уже опубликованных экземпляров**.
     - При отзыве (revocation) запрет вступает в силу немедленно, **до** подготовки нового поколения: публичный рендер видит флаг отзыва выше кэша и сразу вызывает `BlockRenderer::renderFallback(...)`, не читая черновики.
     - Входные данные экземпляров блока, `digest` и история сохраняются. При повторном включении права перепроверяются, но прежние значения не возвращаются публично без нового подтверждения выпускающим.
     - `ModuleLifecycle::disable()` на общем обработчике при отключении одного пакета/сайта не вызывается.

---

## 4. Точки входа и сквозные цепочки вызовов

| Точка входа | Транспорт / процесс | Права ФС и БД | Сквозная цепочка вызовов |
|---|---|---|---|
| **E1. Admin UI (Filament 5)** | HTTP (PHP-FPM), аутентифицированный | Запись: БД приложения, кэши, content files. **Нет записи** в `releases`, `current`, `vendor`, trust dir | `HTTP -> Auth Middleware -> ResolveSite -> PanelAdmitter::admit() -> FlexCmsPanelAdmissionGate -> Filament Panel (FlexCmsFilamentPlugin) -> FlexCmsFilamentSurfaceGate::{authorize*, scopeVisibleQuery} -> [для мутаций/кнопок] Domain Command::handle() (C2 Authorize + TX)` |
| **E2. Public CMS / Storefront / Media** | HTTP (PHP-FPM), гость (отдельный вход без админ-auth) | Только чтение (плюс ограниченный `PlaceOrder` в Store) | `HTTP -> ResolveSite (SiteScope) -> ResolvePage::handle() / ListOffers::handle() / ReadGrantedImage::handle() -> чтение pub_heads (pinned digest) -> проверка PackageRegistry (выше кэша) -> Extensions::handler(BlockRenderer::class, $key)->render() или renderFallback()` |
| **E3. Build / Release (C1)** | CLI на сборочном узле (Node/pnpm только здесь) | Доступ к зафиксированному дереву исходников | `ProfileBootPlan -> ProfiledModuleDiscovery::discover() -> валидация контрактов и запретов -> modules:compile -> packman:plugins (PluginInspector) -> сборка ассетов Themeply -> подпись/архивация N и сверка с N−1` |
| **E4. CLI-воркер дополнений (C9)** | CLI из планировщика (отдельный непривилегированный пользователь) | Запись: закрытое data-хранилище по digest, БД намерений/grants. **Нет записи** в код/`vendor`/`releases` | `Scheduler CLI -> ApplyPackage::handle() -> claim (lease 60 с / renew 20 с / fencing) -> verify (C2 + подписи + grant + BlockRenderer::validateDefinition) -> prepare (digest store) -> lock + AccountContextRunner -> ModuleLifecycle::status()/enable(cascade:false) [GuardedModuleLifecycle + FlexCmsModuleActivationGate] -> enable site package grant` |
| **E5. Замена кода / релиз (C10)** | Привилегированный исполнитель выпуска | Переключение `releases`/`current` | Изолирован от E1 и E4; пересборка/деплой артефакта профиля, выполнение `SchemaSet` миграций релиза, прогрев `modules:compile` |

---

## 5. Где нельзя наивно расширять (архитектурные запреты)

Каждый запрет прямо следует из фактического кода `Packman` и `CoreX`:

1. **Нельзя наивно перебивать биндинг `ModuleLifecycle` в хосте.**
   *Почему:* `CoreX\Foundation\Laravel\PackmanRegistrar` вешает `$app->beforeResolving($this->decorateLifecycle(...))` и оборачивает `ModuleLifecycle` в `GuardedModuleLifecycle` (связывая его с `DatabaseLifecyclePlans`, `DatabaseReferenceAdmission`, `ProviderRemovalGate`, `LifecycleFrame`). Наивное `$app->singleton(ModuleLifecycle::class, ...)` или обход декоратора сломает транзакционные тикеты и защиту ссылок CoreX. Хост вызывает `ModuleLifecycle` через прикладные команды (`ApplyPackage`), не подменяя его.
2. **Нельзя подкладывать `SiteScope` в `Packman\Context\Contracts\ContextScopeInterface` (или перебивать `ContextResolverInterface`).**
   *Почему:* `CoreX\Foundation\Laravel\PackmanRegistrar` уже биндит `ContextResolverInterface` -> `PackmanContextResolver` (singleton) на уровне account/tenant, на котором работают `mod_modules`, `mod_records`, `MediaModule` и `WorkQueueHandlers::tenant(...)`. В коробке C1 `ContextScopeInterface` = единственный account, а `SiteScope` = дочерний скоуп (`scopeType: 'site'`, `scopeId`) в `PanelAdmissionGate`, `Authorize` и `scopeVisibleQuery`.
3. **Нельзя использовать `AllowAllActivationGate` и нельзя напрямую подменять `TaggedModuleActivationGate`.**
   *Почему:* оба класса отмечены `#[Internal]`. `AllowAllActivationGate` предназначен только для фикстур пакетов и нарушает C9 (отсутствие политики должно останавливать новую активацию). Правильный способ — тегировать реализацию хоста `$app->tag([FlexCmsModuleActivationGate::class], ModuleActivationGate::class)`.
4. **Нельзя моделировать купленный блок C9 (`pickup.terms`) как `ExtensionPlugin` и нельзя гейтить его через `PluginActivationGate`.**
   *Почему:* `ExtensionPlugin` — компилируемый кодовый плагин без I/O в иммутабельном графе; `PluginActivationGate::isEnabled(string $pluginId): bool` не принимает ни `ContextScopeInterface`, ни `SiteScope`. Попытка засунуть туда per-site data-пакет сломает изоляцию сайтов, запрет на исполнение кода из C9 и мгновенный отзыв выше кэша.
5. **Нельзя рассчитывать на `ModuleRegistrar` для «выключения» модуля в рантайме.**
   *Почему:* docblock `ModuleRegistrar` прямо фиксирует: регистрация аддитивна на время жизни процесса, метода `unregister()` нет. Выключение модуля — это проверка состояния `ModuleRegistry::isActive()` (плюс per-site статус в `PackageRegistry`) на маршрутах/поверхностях и перезапуск долгоживущих воркеров.
6. **Нельзя вызывать `PanelRegistry::get()`/`all()` до завершения `booted` и нельзя вызывать `register()`/`configure()` после `booted`.**
   *Почему:* `PanelRegistry` бросает `DefinitionException` при чтении до компиляции и `RegistryFrozenException` при записи после заморозки (`isFrozen()`). Вся регистрация панелей — строго в `register()`/`boot()`; чтение — только в обработке запросов/команд.
7. **Нельзя путать два разных `PanelProvider` в `Packman\Panels`.**
   *Почему:* `PanelRegistry::register()` принимает `class-string<Packman\Panels\Builder\PanelProvider>`, тогда как `Packman\Panels\Contracts\Registry\PanelProvider` (`descriptor()`, `access()`) — SPI каталога панелей (`PanelCatalogue`).
8. **Нельзя делать I/O (БД, ФС, сеть, чтение `SiteScope`) внутри `ExtensionPlugin::__construct()`, `manifest()` или `register()`.**
   *Почему:* контракт `ExtensionPlugin` требует zero-argument discovery, константный манифест и отсутствие I/O в декларациях. Все динамические решения (сайт, права, активный пакет) выполняются при резолве/выполнении через сервисы рантайма.
9. **Нельзя считать `FilamentSurfaceGate::authorizePage()` защитой кастомных кнопок/действий.**
   *Почему:* у `authorizePage(string $page, FilamentPanelPlugin $plugin, ?Closure $otherwise = null)` нет аргумента `$action`. Кнопки «Установить», «Отключить», «Опубликовать» обязаны вызывать серверные команды (`RequestInstall`, `DisablePackage`, `Publish`), самостоятельно выполняющие C2-проверку, проверку версии состояния и отпечатка.
10. **Нельзя возвращать `true` в `FilamentSurfaceGate::beforeGate()` для «суперадмина» в обход скоупов и нельзя полагаться на `scopeVisibleQuery` для не-Eloquent запросов.**
    *Почему:* безусловный `true` обойдёт межсайтовые границы и запреты отозванных модулей; а для страниц без Eloquent `Builder` (каталог дополнений, поколения публикаций, витринные запросы) `SiteScope` и `Viewer` передаются явно в Query-сервисы.
11. **Нельзя вызывать `ModuleLifecycle::disable()` (и тем более `uninstall()`) на общем модуле-обработчике при отключении `pickup.terms` на одном сайте.**
    *Почему:* `ModuleLifecycle` действует на весь account (БД); отключение обработчика поломает другие сайты/пакеты, а `uninstall(keepData: false)` переведёт модуль в терминальное состояние `purged` (выход только через `repair()`).
12. **Нельзя вызывать `ModuleLifecycle` из CLI-воркера без контекста `CurrentWorkScope`/`CurrentActor` и нельзя импортировать `CoreX\*\Internal\*` / `Packman\*\Internal\*` из кода хоста.**
    *Почему:* `PackmanRegistrar` завязан на `CurrentWorkScope` и `CurrentActor` через `PackmanActorResolver` и `DatabaseLifecyclePlans`; прямые ссылки на `Internal`-классы сломают совместимость обновлений upstream.
13. **Нельзя тянуть `corex-panels` или `azguard-filament` «про запас» и нельзя оставлять без проверки авто-регистрируемый `MatrixPanel`.**
    *Почему:* `corex-panels` тянет `custom-fields` (прямое предупреждение C1), а `AccessServiceProvider` безусловно регистрирует `MatrixPanel::class`, что без явной проверки/блокировки может протащить непредусмотренный интерфейс в поставку.

---

## 6. Пошаговый план внедрения, зависимости и тесты

Порядок шагов строго отражает граф зависимостей (от сборки профилей и ядра до Filament и C9). Все тесты раскладываются в структуру C1: `tests/Arch/`, `tests/Feature/`, `tests/Acceptance/`.

| Шаг | Зависимости (работы C1/C9) | Что реализуется | Тесты (`Arch` / `Feature` / `Acceptance`) и проверяемые инварианты |
|---|---|---|---|
| **Шаг 1. Профили сборки и явный план загрузки** | Вход: P1 (фиксация версий), `T01`, `T02` | Два корня `profiles/{cms,store}/composer.{json,lock}`, `dont-discover`, `ProfileBootPlan`, `ProfiledModuleDiscovery implements ModuleDiscovery`, сборка `modules:compile` + дамп `PluginInspector` | **`Arch`**: отсутствие Commerz/Storefront/CRM/6-приложений в `profiles/cms` (`composer.lock`, `installed.json`, PSR-4, провайдеры, маршруты, `SchemaSet`, jobs, расписание); запрет импорта `*\Internal\*` из `packages/*`; запрет зависимостей базовых модулей на `store`.<br>**`Feature`**: коллизия ключа/префикса/маршрута, цикл зависимостей или два `OfferSource` роняют сборку/валидацию; `ProfiledModuleDiscovery` отвергает незарегистрированный в профиле пакет.<br>**`Acceptance` (`J1`)**: воспроизводимая сборка обоих корней из зафиксированного дерева с архивом `N` и `N−1`. |
| **Шаг 2. Контекст сайта, скоуп account и ворота активации** | Зависит от Шага 1 (`T03`, `T04`) | `packages/sites` (`ResolveSite`, `SiteScope`, `Viewer`, `Authorize`), `AccountContextRunner`, `FlexCmsModuleActivationGate` (тегированный под `ModuleActivationGate::class`), проверка поведения `CoreX\PackmanRegistrar` | **`Arch`**: `ModuleLifecycle` не перебинжен хостом (при резолве сохраняется обёртка CoreX); `ContextResolverInterface` не подменён на `SiteScope`; `AllowAllActivationGate` отсутствует в prod-контейнере.<br>**`Feature`**: при пустом наборе тегов `ModuleActivationGate` активация падает fail-closed (`activation_gate_unconfigured`); при отказе `FlexCmsModuleActivationGate` `ModuleLifecycle::enable()` откатывается целиком; повторная проверка после обрыва и отсутствие отзыва уже выданных прав при «пропаже портала». |
| **Шаг 3. Модули контента, публикации и медиа + слоты плагинов** | Зависит от Шага 2 (`T05`, `T08`) | `ContentModule` (`SaveDraft`), `Publication` (`ResolvePage`, `PreparePublication`, `Publish`), `MediaPublication` (`PrepareGrant`, `ReadGrantedImage`), `StudioPickup` (`PickupPointType` через `Extensions` слот `FieldTypeDescriptor`) | **`Arch`**: `ExtensionPlugin::manifest()` и `register()` исполняются без соединений БД/ФС; транзакция находится у владельца записи.<br>**`Feature`**: `ResolvePage` и `ReadGrantedImage` работают через отдельный публичный вход без админ-аутентификации (`contracts/fixtures/{read,denied,replay,older-client}`); `PickupPointType` виден через `Extensions::handler()`, а не хардкодом в `content`.<br>**`Acceptance` (`J1`, `J4`)**: сквозное создание черновика -> публикация поколения -> чтение гостем -> отказ на чужом сайте/невалидном grant. |
| **Шаг 4. Мост Packman Panels + Filament 5 (без `corex-panels`/`azguard-filament`)** | Зависит от Шагов 2–3 (`T04`, `T05`, `T14`) | `FlexCmsAdminPanelProvider` (`PanelRegistry`), `FlexCmsPanelAdmissionGate`, `FlexCmsFilamentPlugin` (`isEnforced() === true`), `FlexCmsFilamentSurfaceGate`, проекция слота `AdminSurfaceContribution` в меню Filament, изоляция `MatrixPanel` | **`Arch`**: в `composer.lock` обоих профилей нет `corex-panels`, `custom-fields` и `azguard-filament`; `PanelRegistry::isFrozen() === true` после старта приложения.<br>**`Feature`**:<br>— `PanelAdmitter::admit()` допускает только на сайты из `childScopesWithRole(..., 'site')`;<br>— `scopeVisibleQuery()` жестко режет записи чужого `site_id` (негативный тест утечки);<br>— `authorizeResource`/`authorizePage`/`authorizeWidget` закрывают поверхность при `ModuleRegistry::isActive() === false` даже без рестарта процесса;<br>— `beforeGate` не пропускает незарегистрированную способность в enforced-панели;<br>— `MatrixPanel` и `Departments` не экспонируют доступные маршруты/пункты меню.<br>**`Acceptance` (`J4`)**: пользователь с правом на Сайт A видит и редактирует только Сайт A; переход на URL ресурса Сайта B даёт 403/404. |
| **Шаг 5. Профиль Store поверх тех же мостов** | Зависит от Шага 4 (`T14`, `T15`) | Подключение выбранного набора Commerz (`core`, `catalog`, `pricing`, `inventory`, `shipping`, `sales`) и `packages/storefront` (`OfferSource` через `Capabilities::require`, `ListOffers`, `PlaceOrder`, панель заказов через `AdminSurfaceContribution`) | **`Arch`**: единая копия контейнера/панели/схемы; в `profiles/store` ровно один провайдер `OfferSource`; отсутствуют CRM, биллинг платформы и публичные зависимости от портала при продаже.<br>**`Feature`**: при попытке подключить второй источник цены `Capabilities::require(OfferSource::class)` / валидатор сборки даёт отказ; витрина и заказы изолированы по `store`/`seller`/`channel`.<br>**`Acceptance` (`J4`, `J8`)**: публикация витрины + заказ `PlaceOrder` без внешних портальных зависимостей. |
| **Шаг 6. Купленный декларативный блок C9 (`pickup.terms`)** | Зависит от Шагов 2, 3, 4 (`T17`, `T18`) | `DeclarativeBlocksModule` (без миграций W1, слот `BlockRenderer` -> `declarative-block-v1`), `packages/extensions` (`RequestInstall`, `ApplyPackage`, `DisablePackage`, `PackageRegistry`), UI-страница «Дополнения» в Filament + CLI-воркер | **`Arch`**: веб-процесс E1 не имеет маршрутов/сервисов с записью в код/`vendor`/`releases`; `DeclarativeBlocksModule` не содержит миграций и схемы `pickup.terms`.<br>**`Feature` (трассы C9)**:<br>— **Двойной клик**: два `RequestInstall` с тем же/параллельным запросом не создают дублирующее изменение и не плодят миграций;<br>— **Потеря аренды (lease/fencing)**: старый воркер после истечения lease не может зафиксировать переход `prepared -> enabled`, новый сверяет fencing-номер и завершает безопасно;<br>— **Отказ валидации**: пакет с HTML/JS/CSS/PHP/URL/путём/миграцией/новым правом отклоняется на `claimed -> verified`;<br>— **Двойные ворота `prepared -> enabled`**: отказ или `null` от `ModuleActivationGate` останавливает переход; сам `enabled` обработчика не открывает блок на Сайте B;<br>— **Обрыв между `ModuleLifecycle::enable` и site-grant**: повторный запуск читает `ModuleLifecycle::status()` и корректно завершает или оставляет закрытым;<br>— **Публикация и отзыв**: установка не меняет `pub_heads`; `published` выводится из поколения; отзыв мгновенно включает `renderFallback()` выше кэша без чтения черновиков; данные, `digest` и история сохраняются; повторное включение не публикует старые значения без подтверждения выпускающим; `ModuleLifecycle::disable()` не вызывается при наличии других пользователей.<br>**`Acceptance` (`J7`, `J8`)**: полный цикл покупки/установки `pickup.terms` -> вставка редактором -> публикация -> отключение с резервным видом -> проверка совместимости с эталоном `N−1`. |

---

## 7. Краткий чек-лист проверок upstream в P1 (до фиксации моста)

Чтобы не закладывать ложных допущений и при этом не раздувать core, в P1 нужно подтвердить ровно **5 фактов** по фактическим реализациям upstream (не видным из одних только контрактов):

1. **`ModulesServiceProvider` (Packman):** биндится ли `ModuleActivationGate` по умолчанию на `TaggedModuleActivationGate` (fail-closed) и резолвится ли `ModuleDiscovery` через контейнер в `modules:compile`?
2. **`Packman\Context\Contracts\ContextScopeInterface` & `ModuleStatus` & `PluginRegistrar`:** точные имена методов на этих типах (для `FlexCmsModuleActivationGate`, проверки статуса в `ApplyPackage` и регистрации слотов в `ExtensionPlugin`).
3. **`Packman\Filament`:** автоматически ли пакет подключает `FilamentSurfaceGate::authorize*` и `scopeVisibleQuery` к навигации и запросам Filament 5 без `corex-panels`/`azguard-filament`?
4. **`CoreX\Access\Access\Internal\MatrixPanel`:** регистрирует ли он панель в `PanelRegistry` или HTTP-маршруты безусловно при загрузке `AccessServiceProvider`, и достаточно ли хостового запрета или нужен конфиг-флаг в `corex-access.php`?
5. **`CoreX\Context` / `CoreX\Audit`:** какой публичный (`#[Api]`/`#[Spi]`) механизм задаёт `CurrentWorkScope` и `CurrentActor` в непривилегированном CLI-воркере C9, чтобы `AccountContextRunner` не касался `CoreX\*\Internal\*`?
