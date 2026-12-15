# axiomasoft/packman-panels · исходные типы и методы

`packman@87c028a1e462b9c2aa41159a119f53264547c950` · `packages/panels/src/` · [Карта API](README.md) · [Применение в проекте](../README.md)

Пути относительно дерева репозитория в [срезе](../../../product-launch/synthesis/revisions.md). Число после пути указывает строку объявления. Это статическая выборка из `src/` по PHP-файлам. Она не доказывает разрешение Composer, регистрацию или исполнение. Проверять `use`, атрибуты, типы элементов коллекций и предусловия в указанном файле перед реализацией. Методы показаны по объявлениям, без развёртки наследования, магии и трейтов. Внутренние реализации нужны только для чтения и диагностики.

## Builder

### PanelProvider

`Builder/PanelProvider.php:17` · `kind: SpiKind::Implement, since: '1.0'`

```php
class Packman\Panels\Builder\PanelProvider extends ServiceProvider
  static getId(): string  // L22
  panel(PanelBuilder $panel): PanelBuilder  // L24
  register(): void  // L27
```

## Contracts

### PanelAdmissionGate

`Contracts/Admission/PanelAdmissionGate.php:19` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface Packman\Panels\Contracts\Admission\PanelAdmissionGate
  isMember(Panel $panel, object $subject, ContextScopeInterface $tenant, ?string $scopeType = null, ?string $scopeId = null): bool  // L21
  hasRole(Panel $panel, object $subject, ContextScopeInterface $tenant, ?string $scopeType = null, ?string $scopeId = null): bool  // L29
  childScopesWithRole(Panel $panel, object $subject, ContextScopeInterface $tenant, string $scopeType): array  // L42
  allowsEntry(Panel $panel, object $subject, ContextScopeInterface $tenant, string|UnitEnum $permission, ?string $scopeType = null, ?string $scopeId = null): bool  // L49
```

### PanelAdmitter

`Contracts/Admission/PanelAdmitter.php:16` · `проверить атрибуты в исходнике`

```php
interface Packman\Panels\Contracts\Admission\PanelAdmitter
  admit(Panel $panel, object $subject, ContextScopeInterface $tenant, ?string $scopeType = null, ?string $scopeId = null): ?AdmissionResult  // L18
```

### PanelPolicyResolver

`Contracts/Admission/PanelPolicyResolver.php:16` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface Packman\Panels\Contracts\Admission\PanelPolicyResolver
  canView(SubjectChain $chain, string $panelKey, string $slotKey): bool  // L18
  canUpdate(SubjectChain $chain, string $panelKey, string $slotKey): bool  // L20
  editVersion(string $tenantId): string  // L22
  findBinding(SubjectChain $chain, string $panelKey, string $slotKey): ?array  // L27
  resolveFields(SubjectChain $chain, PanelSlot $slot, string $panelKey): array  // L46
```

### PanelCatalogue

`Contracts/Registry/PanelCatalogue.php:16` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface Packman\Panels\Contracts\Registry\PanelCatalogue
  forEntity(PanelContext $context, EntityReference $entity): array  // L19
  access(PanelContext $context, PanelReference $panel): PanelAccess  // L21
```

### PanelPlugin

`Contracts/Registry/PanelPlugin.php:16` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface Packman\Panels\Contracts\Registry\PanelPlugin
  id(): string  // L18
  register(PanelBuilder $panel, PanelPluginContext $context): void  // L20
```

### PanelProvider

`Contracts/Registry/PanelProvider.php:15` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface Packman\Panels\Contracts\Registry\PanelProvider
  descriptor(): PanelDescriptor  // L17
  access(PanelContext $context, PanelReference $panel): PanelAccess  // L19
```

### PanelRegistry

`Contracts/Registry/PanelRegistry.php:26` · `проверить атрибуты в исходнике`

```php
interface Packman\Panels\Contracts\Registry\PanelRegistry
  get(string $id): Panel  // L32
  find(string $id): ?Panel  // L37
  all(): array  // L44
  forModel(string $modelClass): array  // L52
  defaultFor(string $modelClass): ?Panel  // L61
  register(string $providerClass): void  // L71
  replace(string $providerClass): void  // L82
  configure(string $id, Closure $callback): void  // L91
  configureAll(Closure $callback): void  // L100
  isFrozen(): bool  // L102
```

### PanelFormProjector

`Contracts/Subjects/PanelFormProjector.php:15` · `проверить атрибуты в исходнике`

```php
interface Packman\Panels\Contracts\Subjects\PanelFormProjector
  project(Panel $panel, SubjectNode $subject, string $slotKey): PanelFormData  // L21
```

### PanelSubjectResolver

`Contracts/Subjects/PanelSubjectResolver.php:13` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface Packman\Panels\Contracts\Subjects\PanelSubjectResolver
  resolve(SubjectNode $leaf): ?SubjectChain  // L16
```

### SubjectChainResolver

`Contracts/Subjects/SubjectChainResolver.php:13` · `проверить атрибуты в исходнике`

```php
interface Packman\Panels\Contracts\Subjects\SubjectChainResolver
  resolve(SubjectNode $leaf): SubjectChain  // L18
  verify(SubjectChain $supplied): void  // L23
```

## Data

### PanelPluginContext

`Data/Panel/PanelPluginContext.php:14` · `kind: SpiKind::Call, since: '1.0'`

```php
class Packman\Panels\Data\Panel\PanelPluginContext
  __construct(private string $panelId, private string $pluginId, private string $buildId)  // L19
  panelId(): string  // L25
  pluginId(): string  // L30
  buildId(): string  // L35
```

## Internal

### EntityViewSchemaProvider

`Internal/Subjects/EntityViewSchemaProvider.php:20` · `проверить атрибуты в исходнике`

```php
class Packman\Panels\Internal\Subjects\EntityViewSchemaProvider implements ViewSchemaProvider
  __construct(private EntityRegistry $entities)  // L22
  schema(ViewContext $context, string $entityHandle): ViewSchema  // L24
```

## Laravel

### PanelsBindingsRegistrar

`Laravel/PanelsBindingsRegistrar.php:43` · `kind: SpiKind::Call, since: '1.0'`

```php
class Packman\Panels\Laravel\PanelsBindingsRegistrar implements PackageRegistrar
  register(Application $app): void  // L46
  boot(Application $app): void  // L111
```

### PanelsServiceProvider

`Laravel/PanelsServiceProvider.php:18` · `kind: SpiKind::Call, since: '1.0'`

```php
class Packman\Panels\Laravel\PanelsServiceProvider extends ServiceProvider
  register(): void  // L29
  boot(): void  // L39
```

## SavedViews

### SavedViewRepository

`SavedViews/Contracts/SavedViewRepository.php:15` · `проверить атрибуты в исходнике`

```php
interface Packman\Panels\SavedViews\Contracts\SavedViewRepository
  viewsFor(ViewContext $context, ViewScope $scope): array  // L18
  save(ViewContext $context, SaveViewInput $input): SavedViewRef  // L20
  delete(ViewContext $context, string $viewId): void  // L22
  setDefault(ViewContext $context, string $viewId): SavedViewRef  // L24
  compile(ViewContext $context, string $viewId): SavedQuery  // L26
```

### ViewAccessPolicy

`SavedViews/Contracts/ViewAccessPolicy.php:14` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface Packman\Panels\SavedViews\Contracts\ViewAccessPolicy
  allows(ViewContext $context, ViewAction $action, ViewSubject $subject): bool  // L16
```

### ViewSchemaProvider

`SavedViews/Contracts/ViewSchemaProvider.php:13` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface Packman\Panels\SavedViews\Contracts\ViewSchemaProvider
  schema(ViewContext $context, string $entityHandle): ViewSchema  // L15
```

### UnavailableViewSchemaProvider

`SavedViews/Internal/UnavailableViewSchemaProvider.php:14` · `проверить атрибуты в исходнике`

```php
class Packman\Panels\SavedViews\Internal\UnavailableViewSchemaProvider implements ViewSchemaProvider
  schema(ViewContext $context, string $entityHandle): ViewSchema  // L16
```

### SavedViewRepositoryFactory

`SavedViews/Laravel/SavedViewRepositoryFactory.php:21` · `kind: SpiKind::Call, since: '1.0'`

```php
class Packman\Panels\SavedViews\Laravel\SavedViewRepositoryFactory
  make(Application $app): SavedViewRepository  // L23
```

### SavedViewsBindingsRegistrar

`SavedViews/Laravel/SavedViewsBindingsRegistrar.php:24` · `kind: SpiKind::Call, since: '1.0'`

```php
class Packman\Panels\SavedViews\Laravel\SavedViewsBindingsRegistrar implements PackageRegistrar
  register(Application $app): void  // L29
```
