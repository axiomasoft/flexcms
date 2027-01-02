# Публикация инструментов для агентов (MCP Tools)

[Все пакеты](README.md) · [`core/tools`](../../core/tools)

Формирует доступный субъекту каталог инструментов, проверяет схемы и ограничивает исполнение поверх [Operations](operations.md). Инструмент должен быть явно объявлен.

## Пример

Получите каталог для текущего обращения через [`ToolCatalogue`](../../core/tools/src/Contracts/ToolCatalogue.php).

```php
$view = $catalogue->discover($requestContext);
```

## Типичная ошибка и защита

Нельзя считать ранее показанную команду разрешением на запуск. Сверяйте действующий контракт и права при вызове, сохраняйте `AiAgentPolicyGuard`. Агент может подготовить черновик, а защищённое действие требует отдельного уполномоченного субъекта.

## Стоимость

Объём каталога и стоимость проверки зависят от числа схем. Не переиспользуйте результаты обнаружения между разными субъектами или областями.

<!-- package-reference:start -->

## Сведения из кода

| Что искать | Где смотреть |
| --- | --- |
| Composer | [`flexcms/tools`](../../core/tools/composer.json) · `platform` · `module` |
| Провайдеры Laravel | [`Flex\Tools\ToolsServiceProvider`](../../core/tools/src/ToolsServiceProvider.php) |
| Модуль Packman | — |
| Зависит от | [access](access.md) `^2.0`, [foundation](foundation.md) `^2.0`, [operations](operations.md) `^2.0` |
| Нужен пакетам | [content](content.md), [publication](publication.md) |
| Остальные требования | `axiomasoft/packman ^0.1`, `axiomasoft/packman-modules ^0.1.1`, `composer-runtime-api ^2.1`, `ext-filter *`, `illuminate/auth ^13.0`, `illuminate/console ^13.0`, `illuminate/contracts ^13.0`, `illuminate/database ^13.0`, `illuminate/http ^13.0`, `illuminate/support ^13.0`, `illuminate/validation ^13.0`, `php >=8.5 <8.7`, `symfony/http-kernel ^7.2\|^8.0` |

### Интерфейсы

- `Contracts` · [`McpPromptProvider`](../../core/tools/src/Contracts/McpPromptProvider.php), [`McpResourceProvider`](../../core/tools/src/Contracts/McpResourceProvider.php), [`ToolCatalogue`](../../core/tools/src/Contracts/ToolCatalogue.php), [`ToolExecutionGuard`](../../core/tools/src/Contracts/ToolExecutionGuard.php), [`ToolInvoker`](../../core/tools/src/Contracts/ToolInvoker.php), [`ToolPolicy`](../../core/tools/src/Contracts/ToolPolicy.php), [`ToolRequestContext`](../../core/tools/src/Contracts/ToolRequestContext.php), [`ToolSchemaValidator`](../../core/tools/src/Contracts/ToolSchemaValidator.php)

### Хранение данных

Миграций в пакете нет.

<details>
<summary>Связанные тесты (7)</summary>

- [`tests/Acceptance/Journey/PlatformEndToEndJourneysTest.php`](../../tests/Acceptance/Journey/PlatformEndToEndJourneysTest.php)
- [`tests/Feature/Tools/CmsMcpAndCliTest.php`](../../tests/Feature/Tools/CmsMcpAndCliTest.php)
- [`tests/Feature/Tools/McpAiSecurityTest.php`](../../tests/Feature/Tools/McpAiSecurityTest.php)
- [`tests/Feature/Tools/TypedDeclaredToolTest.php`](../../tests/Feature/Tools/TypedDeclaredToolTest.php)
- [`tests/Unit/Core/CorePackagesSmokeTest.php`](../../tests/Unit/Core/CorePackagesSmokeTest.php)
- [`tests/Unit/Core/Operations/OperationBusTest.php`](../../tests/Unit/Core/Operations/OperationBusTest.php)
- [`tests/Unit/Core/Tools/McpHardeningTest.php`](../../tests/Unit/Core/Tools/McpHardeningTest.php)

</details>

<!-- package-reference:end -->
