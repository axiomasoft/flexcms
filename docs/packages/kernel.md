# Базовые типы и инварианты (Kernel)

[Все пакеты](README.md) · [`core/kernel`](../../core/kernel)

Общие для всех продуктов идентификаторы, области, события, проверка SQL и точная арифметика. Пересчёт по курсу и форматирование для пользователя находятся в [Intl](intl.md).

## Пример

Получите целое число копеек из строкового ввода через [`MoneyAmount`](../../core/kernel/src/Money/MoneyAmount.php).

```php
$price = MoneyAmount::fromDecimal('19.90', 'RUB');
$kopeks = $price->minorUnits(); // 1990
```

## Типичная ошибка и защита

Промежуточный `float` теряет точность ещё до проверки. Принимайте десятичную строку, обрабатывайте ошибку масштаба или переполнения, храните валюту вместе с суммой. У JPY и RUB разное число дробных знаков.

## Стоимость

Преобразование выполняется в памяти. В массовом импорте разбирайте цену один раз на строку, затем используйте целые минимальные единицы.

<!-- package-reference:start -->

## Сведения из кода

| Что искать | Где смотреть |
| --- | --- |
| Composer | [`flexcms/kernel`](../../core/kernel/composer.json) · `foundation` · `library` |
| Провайдеры Laravel | — |
| Модуль Packman | — |
| Зависит от | [sdk](sdk.md) `^2.0` |
| Нужен пакетам | [admin-kit](admin-kit.md), [custom-fields](custom-fields.md), [dam](dam.md), [extensions](extensions.md), [foundation](foundation.md), [import-export](import-export.md), [intl](intl.md), [operations](operations.md), [outbox](outbox.md), [panels](panels.md), [runtime](runtime.md), [scheduler](scheduler.md), [search](search.md), [system](system.md), [tenancy](tenancy.md), [testing](testing.md), [webhooks](webhooks.md), [wire](wire.md), [workflow](workflow.md), [content](content.md), [forms](forms.md), [publication](publication.md), [render](render.md), [site](site.md) |
| Остальные требования | `brick/math ^1.0`, `ext-hash *`, `ext-json *`, `ext-mbstring *`, `ext-pdo *`, `illuminate/database ^13.0`, `php >=8.5 <8.7` |
| Файлы Events | [`DomainEvent`](../../core/kernel/src/Events/DomainEvent.php), [`EventCodec`](../../core/kernel/src/Events/EventCodec.php), [`EventEnvelope`](../../core/kernel/src/Events/EventEnvelope.php) |

### Интерфейсы

- `Database` · [`ScopedDatabasePort`](../../core/kernel/src/Database/ScopedDatabasePort.php)
- `Entitlements` · [`LocalEntityCapPort`](../../core/kernel/src/Entitlements/LocalEntityCapPort.php), [`PreparedEntityCap`](../../core/kernel/src/Entitlements/PreparedEntityCap.php), [`TariffGatePort`](../../core/kernel/src/Entitlements/TariffGatePort.php)
- `Events` · [`DomainEvent`](../../core/kernel/src/Events/DomainEvent.php), [`EventCodec`](../../core/kernel/src/Events/EventCodec.php)
- `Ports` · [`AuditPort`](../../core/kernel/src/Ports/AuditPort.php), [`McpToolPort`](../../core/kernel/src/Ports/McpToolPort.php), [`PersonalDataMarker`](../../core/kernel/src/Ports/PersonalDataMarker.php), [`RetentionPolicy`](../../core/kernel/src/Ports/RetentionPolicy.php)
- `Runtime` · [`Resettable`](../../core/kernel/src/Runtime/Resettable.php)

### Хранение данных

Миграций в пакете нет.

<details>
<summary>Связанные тесты (51)</summary>

- [`tests/Acceptance/EcosystemUnificationAcceptanceTest.php`](../../tests/Acceptance/EcosystemUnificationAcceptanceTest.php)
- [`tests/Arch/OctaneSafetyArchTest.php`](../../tests/Arch/OctaneSafetyArchTest.php)
- [`tests/Feature/Access/SecurityHardeningRegressionTest.php`](../../tests/Feature/Access/SecurityHardeningRegressionTest.php)
- [`tests/Feature/Core/AssembledDistributedTest.php`](../../tests/Feature/Core/AssembledDistributedTest.php)
- [`tests/Feature/Core/AssembledModularBoxTest.php`](../../tests/Feature/Core/AssembledModularBoxTest.php)
- [`tests/Feature/Core/AssembledOctaneStateTest.php`](../../tests/Feature/Core/AssembledOctaneStateTest.php)
- [`tests/Feature/Core/AssembledOutboxDeliveryTest.php`](../../tests/Feature/Core/AssembledOutboxDeliveryTest.php)
- [`tests/Feature/Core/AssembledRuntimeConfigTest.php`](../../tests/Feature/Core/AssembledRuntimeConfigTest.php)
- [`tests/Feature/Core/ClassicOutboxPg17Test.php`](../../tests/Feature/Core/ClassicOutboxPg17Test.php)
- [`tests/Feature/Core/PartitionedOutboxAndIntentPg17Test.php`](../../tests/Feature/Core/PartitionedOutboxAndIntentPg17Test.php)
- [`tests/Feature/Core/WireCommandStorePg17Test.php`](../../tests/Feature/Core/WireCommandStorePg17Test.php)
- [`tests/Feature/Modules/AssembledModuleStateTest.php`](../../tests/Feature/Modules/AssembledModuleStateTest.php)
- [`tests/Feature/Tools/TypedDeclaredToolTest.php`](../../tests/Feature/Tools/TypedDeclaredToolTest.php)
- [`tests/Unit/Core/AdminKit/AdminAssetRegistryMemoTest.php`](../../tests/Unit/Core/AdminKit/AdminAssetRegistryMemoTest.php)
- [`tests/Unit/Core/ConfigurationTest.php`](../../tests/Unit/Core/ConfigurationTest.php)
- [`tests/Unit/Core/CorePackagesSmokeTest.php`](../../tests/Unit/Core/CorePackagesSmokeTest.php)
- [`tests/Unit/Core/Kernel/Base64UrlTest.php`](../../tests/Unit/Core/Kernel/Base64UrlTest.php)
- [`tests/Unit/Core/Kernel/DomainProblemTest.php`](../../tests/Unit/Core/Kernel/DomainProblemTest.php)
- [`tests/Unit/Core/Kernel/EqualJitterBackoffTest.php`](../../tests/Unit/Core/Kernel/EqualJitterBackoffTest.php)
- [`tests/Unit/Core/Kernel/EventsAndPortsTest.php`](../../tests/Unit/Core/Kernel/EventsAndPortsTest.php)
- [`tests/Unit/Core/Kernel/ExternalIoGuardAndAllowlistSchemaTest.php`](../../tests/Unit/Core/Kernel/ExternalIoGuardAndAllowlistSchemaTest.php)
- [`tests/Unit/Core/Kernel/FlexTenantMigrationAndRlsBuilderTest.php`](../../tests/Unit/Core/Kernel/FlexTenantMigrationAndRlsBuilderTest.php)
- [`tests/Unit/Core/Kernel/JcsRfc8785PureFormatterTest.php`](../../tests/Unit/Core/Kernel/JcsRfc8785PureFormatterTest.php)
- [`tests/Unit/Core/Kernel/LocalPortTransactionGuardTest.php`](../../tests/Unit/Core/Kernel/LocalPortTransactionGuardTest.php)
- [`tests/Unit/Core/Kernel/MigrationDownGuardTest.php`](../../tests/Unit/Core/Kernel/MigrationDownGuardTest.php)
- [`tests/Unit/Core/Kernel/MoneyAmountTest.php`](../../tests/Unit/Core/Kernel/MoneyAmountTest.php)
- [`tests/Unit/Core/Kernel/PgTableReferenceScannerTest.php`](../../tests/Unit/Core/Kernel/PgTableReferenceScannerTest.php)
- [`tests/Unit/Core/Kernel/ScopeTest.php`](../../tests/Unit/Core/Kernel/ScopeTest.php)
- [`tests/Unit/Core/Kernel/SqlStatementAnalyzerTest.php`](../../tests/Unit/Core/Kernel/SqlStatementAnalyzerTest.php)
- [`tests/Unit/Core/Kernel/StateMachineAndSqlGuardTest.php`](../../tests/Unit/Core/Kernel/StateMachineAndSqlGuardTest.php)
- [`tests/Unit/Core/Kernel/Support/AtomicFileTest.php`](../../tests/Unit/Core/Kernel/Support/AtomicFileTest.php)
- [`tests/Unit/Core/Kernel/Support/BoundedCacheTest.php`](../../tests/Unit/Core/Kernel/Support/BoundedCacheTest.php)
- [`tests/Unit/Core/Kernel/Support/SlugAndUuidTest.php`](../../tests/Unit/Core/Kernel/Support/SlugAndUuidTest.php)
- [`tests/Unit/Core/Kernel/Support/TypedValueTest.php`](../../tests/Unit/Core/Kernel/Support/TypedValueTest.php)
- [`tests/Unit/Core/Kernel/TenantSqlTransactionTest.php`](../../tests/Unit/Core/Kernel/TenantSqlTransactionTest.php)
- [`tests/Unit/Core/Kernel/TenantTransactionPoisonPersistenceAndRttTest.php`](../../tests/Unit/Core/Kernel/TenantTransactionPoisonPersistenceAndRttTest.php)
- [`tests/Unit/Core/Kernel/UuidV7MonotonicTest.php`](../../tests/Unit/Core/Kernel/UuidV7MonotonicTest.php)
- [`tests/Unit/Core/Operations/JsonCanonicalAndIdempotencyTest.php`](../../tests/Unit/Core/Operations/JsonCanonicalAndIdempotencyTest.php)
- [`tests/Unit/Core/Operations/OperationBusReflectionCacheTest.php`](../../tests/Unit/Core/Operations/OperationBusReflectionCacheTest.php)
- [`tests/Unit/Core/Operations/OperationBusTest.php`](../../tests/Unit/Core/Operations/OperationBusTest.php)
- [`tests/Unit/Core/Outbox/MessagingMigrationTest.php`](../../tests/Unit/Core/Outbox/MessagingMigrationTest.php)
- [`tests/Unit/Core/Outbox/OutboxSchemaAndStateMachineTest.php`](../../tests/Unit/Core/Outbox/OutboxSchemaAndStateMachineTest.php)
- [`tests/Unit/Core/Runtime/AppBootstrapAndTopologyTest.php`](../../tests/Unit/Core/Runtime/AppBootstrapAndTopologyTest.php)
- [`tests/Unit/Core/Runtime/CellBootstrapTest.php`](../../tests/Unit/Core/Runtime/CellBootstrapTest.php)
- [`tests/Unit/Core/Runtime/OctaneWorkerIsolationTest.php`](../../tests/Unit/Core/Runtime/OctaneWorkerIsolationTest.php)
- [`tests/Unit/Core/Runtime/RuntimeHardeningTest.php`](../../tests/Unit/Core/Runtime/RuntimeHardeningTest.php)
- [`tests/Unit/Core/Runtime/TopologyPolicyTest.php`](../../tests/Unit/Core/Runtime/TopologyPolicyTest.php)
- [`tests/Unit/Core/Runtime/WorkerStateRegistryTest.php`](../../tests/Unit/Core/Runtime/WorkerStateRegistryTest.php)
- [`tests/Unit/Core/Tenancy/IdTokenVerifierAndJwksKeySetTest.php`](../../tests/Unit/Core/Tenancy/IdTokenVerifierAndJwksKeySetTest.php)
- [`tests/Unit/Core/Webhooks/WebhookOperationTypedTest.php`](../../tests/Unit/Core/Webhooks/WebhookOperationTypedTest.php)
- [`tests/Unit/Core/Wire/WireProtocolAndSigningTest.php`](../../tests/Unit/Core/Wire/WireProtocolAndSigningTest.php)

</details>

<!-- package-reference:end -->
