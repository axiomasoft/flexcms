# Запуск приложения и топология (Runtime)

[Все пакеты](README.md) · [`core/runtime`](../../core/runtime)

Подключает приложения, компилирует общую топологию, готовит соединения и очищает состояние обработчиков. Приложение может обслуживать несколько [сайтов](site.md).

## Пример

При сборке реестра проверьте уникальность префиксов приложений через [`AppDescriptor`](../../core/runtime/src/Apps/AppDescriptor.php).

```php
AppDescriptor::assertNoWirePrefixCollision($slugs);
$prefix = $app->wirePrefix();
```

## Типичная ошибка и защита

Разные имена могут совпасть после нормализации префикса таблиц. Проверяйте все приложения совместно, сверяйте `appId` при входе и очищайте контекст долгоживущего процесса между заданиями.

## Стоимость

Разделяйте время компиляции топологии и стоимость пользовательского запроса. Для выбранного [режима развёртывания](../operations/TOPOLOGIES.md) измеряйте переключения соединений и повторную инициализацию работников.

<!-- package-reference:start -->

## Сведения из кода

| Что искать | Где смотреть |
| --- | --- |
| Composer | [`flexcms/runtime`](../../core/runtime/composer.json) · `platform` · `module` |
| Провайдеры Laravel | [`Flex\Runtime\RuntimeServiceProvider`](../../core/runtime/src/RuntimeServiceProvider.php) |
| Модуль Packman | — |
| Зависит от | [foundation](foundation.md) `2.0.0`, [kernel](kernel.md) `2.0.0`, [operations](operations.md) `2.0.0`, [outbox](outbox.md) `2.0.0`, [sdk](sdk.md) `2.0.0`, [wire](wire.md) `2.0.0` |
| Нужен пакетам | [testing](testing.md) |
| Остальные требования | `axiomasoft/packman-schema ^0.1`, `axiomasoft/tenant ^1.0`, `axiomasoft/tenant-laravel ^1.0`, `ext-hash *`, `ext-json *`, `ext-mbstring *`, `ext-pdo *`, `ext-pdo_pgsql *`, `ext-sodium *`, `laravel/framework ^13.0`, `php >=8.5 <8.7` |
| Конфигурация | [`runtime.otel_pii`](../../core/runtime/src/Bootstrap/RedactionSection.php), [`topology`](../../core/runtime/src/Bootstrap/TopologySection.php) |
| Artisan | [`flex:topology:compile`](../../core/runtime/src/Console/CompileTopologyCommand.php), [`runtime:progress-check`](../../core/runtime/src/ProgressCheckCommand.php) |

### Хранение данных

| Миграция | Создаваемые таблицы |
| --- | --- |
| [`2026_12_30_000100_create_rt_apps_tables.php`](../../core/runtime/database/migrations/2026_12_30_000100_create_rt_apps_tables.php) | `rt_apps`, `rt_app_module_bindings` |

<details>
<summary>Связанные тесты (13)</summary>

- [`tests/Acceptance/EcosystemUnificationAcceptanceTest.php`](../../tests/Acceptance/EcosystemUnificationAcceptanceTest.php)
- [`tests/Arch/OctaneSafetyArchTest.php`](../../tests/Arch/OctaneSafetyArchTest.php)
- [`tests/Feature/Core/AssembledDistributedTest.php`](../../tests/Feature/Core/AssembledDistributedTest.php)
- [`tests/Feature/Core/AssembledOctaneStateTest.php`](../../tests/Feature/Core/AssembledOctaneStateTest.php)
- [`tests/Feature/Core/EditionCompositionBindingsTest.php`](../../tests/Feature/Core/EditionCompositionBindingsTest.php)
- [`tests/Unit/Core/Runtime/ActiveScopeParticipantTest.php`](../../tests/Unit/Core/Runtime/ActiveScopeParticipantTest.php)
- [`tests/Unit/Core/Runtime/AppBootstrapAndTopologyTest.php`](../../tests/Unit/Core/Runtime/AppBootstrapAndTopologyTest.php)
- [`tests/Unit/Core/Runtime/CellBootstrapTest.php`](../../tests/Unit/Core/Runtime/CellBootstrapTest.php)
- [`tests/Unit/Core/Runtime/FileSecretsKeyRingTest.php`](../../tests/Unit/Core/Runtime/FileSecretsKeyRingTest.php)
- [`tests/Unit/Core/Runtime/OctaneWorkerIsolationTest.php`](../../tests/Unit/Core/Runtime/OctaneWorkerIsolationTest.php)
- [`tests/Unit/Core/Runtime/RuntimeHardeningTest.php`](../../tests/Unit/Core/Runtime/RuntimeHardeningTest.php)
- [`tests/Unit/Core/Runtime/TopologyPolicyTest.php`](../../tests/Unit/Core/Runtime/TopologyPolicyTest.php)
- [`tests/Unit/Core/Webhooks/WebhookSignerAndWireHardeningTest.php`](../../tests/Unit/Core/Webhooks/WebhookSignerAndWireHardeningTest.php)

</details>

<!-- package-reference:end -->
