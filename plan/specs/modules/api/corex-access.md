# axiomasoft/corex-access · исходные типы и методы

`corex@84374d24600ddf9b76261a249f479024417a67a2` · `packages/access/src/` · [Карта API](README.md) · [Применение в проекте](../README.md)

Пути относительно дерева репозитория в [срезе](../../../product-launch/synthesis/revisions.md). Число после пути указывает строку объявления. Это статическая выборка из `src/` по PHP-файлам. Она не доказывает разрешение Composer, регистрацию или исполнение. Проверять `use`, атрибуты, типы элементов коллекций и предусловия в указанном файле перед реализацией. Методы показаны по объявлениям, без развёртки наследования, магии и трейтов. Внутренние реализации нужны только для чтения и диагностики.

## Access

### PanelAccessChecker

`Access/Internal/PanelAccessChecker.php:25` · `проверить атрибуты в исходнике`

```php
class CoreX\Access\Access\Internal\PanelAccessChecker implements AccessChecker, ScopeResolver
  __construct(private AzGuard $authorization, private CoreXAccessContextMapper $contexts, private AuthOptions $options, private EntityRegistry $entities, private EntityActivity $activity, private MatrixPermissions $matrix, private ScopePredicate $predicate)  // L27
  allowed(Principal $p, string $entityKey, string $action): bool  // L37
  canOnRecord(Principal $p, string $action, object $record): bool  // L42
  apply(Builder $q, Principal $p, string $entityKey, string $action, ?RecordContext $ctx = null): Builder  // L55
```

## Пакет

### AccessServiceProvider

`AccessServiceProvider.php:24` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Access\AccessServiceProvider extends ServiceProvider
  register(): void  // L30
  boot(): void  // L47
```

## Contracts

### AccessChecker

`Contracts/AccessChecker.php:13` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface CoreX\Access\Contracts\AccessChecker
  allowed(Principal $p, string $entityKey, string $action): bool  // L16
  canOnRecord(Principal $p, string $action, object $record): bool  // L18
```

### RoleMatrixCompiler

`Contracts/RoleMatrixCompiler.php:15` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface CoreX\Access\Contracts\RoleMatrixCompiler
  compile(string $roleId): void  // L17
  recompileAll(): void  // L20
```

## Identity

### PrincipalUserProvider

`Identity/Laravel/PrincipalUserProvider.php:38` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Access\Identity\Laravel\PrincipalUserProvider implements UserProvider
  __construct(private AuthOptions $options)  // L40
  retrieveById($identifier): ?Authenticatable  // L45
  retrieveByToken($identifier, #[SensitiveParameter] mixed $token): ?Authenticatable  // L56
  updateRememberToken(Authenticatable $user, #[SensitiveParameter] mixed $token): void  // L63
  retrieveByCredentials(#[SensitiveParameter] array $credentials): ?Authenticatable  // L70
  validateCredentials(Authenticatable $user, #[SensitiveParameter] array $credentials): bool  // L90
  rehashPasswordIfRequired(Authenticatable $user, #[SensitiveParameter] array $credentials, bool $force = false): void  // L104
```

## Laravel

### AccessBindingsRegistrar

`Laravel/AccessBindingsRegistrar.php:36` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Access\Laravel\AccessBindingsRegistrar implements PackageRegistrar
  register(Application $app): void  // L39
  boot(Application $app): void  // L73
```

### AccessIntegrationRegistrar

`Laravel/AccessIntegrationRegistrar.php:26` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Access\Laravel\AccessIntegrationRegistrar implements PackageRegistrar
  register(Application $app): void  // L29
  boot(Application $app): void  // L32
```

### AuthOptions

`Laravel/AuthOptions.php:12` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Access\Laravel\AuthOptions
  __construct(public string $panel, public ?string $cacheStore, public ?string $workspaceScopeClass, public bool $identityEnabled, public ?string $identityConnection, public string $identityTable, public array $identityColumns, public array $policyPanels = [])  // L18
  static fromArray(array $config): self  // L30
```

### PrincipalIdentity

`Laravel/PrincipalIdentity.php:19` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Access\Laravel\PrincipalIdentity implements Authenticatable, Principal
  __construct(private PrincipalType $type, private string $id, private ?string $passwordHash = null)  // L21
  static fromPrincipal(Principal $principal): self  // L27
  principalType(): PrincipalType  // L33
  principalId(): string  // L39
  getMorphClass(): string  // L45
  getAuthIdentifierName(): string  // L51
  getAuthIdentifier(): string  // L57
  getAuthPasswordName(): string  // L63
  getAuthPassword(): string  // L76
  getRememberToken(): ?string  // L82
  setRememberToken(mixed $value): void  // L88
  getRememberTokenName(): string  // L94
```

### ScopeResolver

`Laravel/ScopeResolver.php:19` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface CoreX\Access\Laravel\ScopeResolver
  apply(Builder $q, Principal $p, string $entityKey, string $action, ?RecordContext $ctx = null): Builder  // L27
```

## Matrix

### EntityActivity

`Matrix/Contracts/EntityActivity.php:12` · `kind: SpiKind::Call, since: '1.0'`

```php
interface CoreX\Access\Matrix\Contracts\EntityActivity
  isActive(string $entityKey): bool  // L14
```

### ScopeMapVersions

`Matrix/Contracts/ScopeMapVersions.php:12` · `kind: SpiKind::Call, since: '1.0'`

```php
interface CoreX\Access\Matrix\Contracts\ScopeMapVersions
  current(string $roleId): int  // L14
```

### MatrixPortBindings

`Matrix/Laravel/MatrixPortBindings.php:17` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Access\Matrix\Laravel\MatrixPortBindings
  static register(Application $app): void  // L19
```

## Roles

### RoleMatrixData

`Roles/Laravel/RoleMatrixData.php:16` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Access\Roles\Laravel\RoleMatrixData
  static role(string $roleId): RoleView  // L18
  static matrix(?string $roleId = null): array  // L26
  static roleIds(): array  // L36
```

### SystemRoleImmutable

`Roles/Laravel/SystemRoleImmutable.php:24` · `kind: SpiKind::Call, since: '1.0'`

```php
trait CoreX\Access\Roles\Laravel\SystemRoleImmutable
  static withSystemMutationAllowed(callable $callback): mixed  // L32
```
