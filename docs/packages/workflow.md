# Согласование и выполнение процессов (Workflow)

[Все пакеты](README.md) · [`core/workflow`](../../core/workflow)

Фиксирует намерение запуска процесса, связывает его с версией определения, обслуживает согласования и переходы. Адаптер движка подключается через `EngineAdapter`.

## Пример

В действующей транзакции владельца запишите намерение через [`WorkflowBinding`](../../core/workflow/src/Contracts/WorkflowBinding.php) на том же соединении.

```php
$capture = $workflow->capture($trigger, $connection);
```

## Типичная ошибка и защита

Запуск внешнего процесса до фиксации данных оставляет работу после отката. Используйте стабильный ключ запроса. Ключ внешнего эффекта назначает Workflow. Проверяйте полномочия и срок действия каждого согласования.

## Стоимость

Разделяйте время записи намерения и ожидание движка. Следите за необработанными запусками, просроченными согласованиями и попытками сверки результата.

<!-- package-reference:start -->

## Сведения из кода

| Что искать | Где смотреть |
| --- | --- |
| Composer | [`flexcms/workflow`](../../core/workflow/composer.json) · `platform` · `module` |
| Провайдеры Laravel | [`Flex\Workflow\WorkflowServiceProvider`](../../core/workflow/src/WorkflowServiceProvider.php) |
| Модуль Packman | [`Flex\Workflow\WorkflowModule`](../../core/workflow/src/WorkflowModule.php) |
| Префикс модуля | `wfl` |
| Фасеты | `WithSchema` |
| Зависит от | [foundation](foundation.md) `^2.0`, [kernel](kernel.md) `^2.0` |
| Нужен пакетам | [publication](publication.md) |
| Остальные требования | `axiomasoft/packman ^0.1`, `axiomasoft/packman-modules ^0.1.1`, `axiomasoft/packman-schema ^0.1`, `ext-filter *`, `illuminate/contracts ^13.0`, `illuminate/database ^13.0`, `illuminate/support ^13.0`, `php >=8.5 <8.7`, `psr/clock ^1.0` |
| Конфигурация | [`flex-workflow.php`](../../core/workflow/config/flex-workflow.php) |
| Artisan | [`flex:approvals:expire`](../../core/workflow/src/Approvals/Console/ExpireApprovalBatchesCommand.php), [`flex:workflow:sweep`](../../core/workflow/src/Execution/Laravel/Commands/SweepWorkflowIntents.php) |

### Интерфейсы

- `Contracts` · [`EngineAdapter`](../../core/workflow/src/Contracts/EngineAdapter.php), [`WorkflowBinding`](../../core/workflow/src/Contracts/WorkflowBinding.php)

### Хранение данных

| Миграция | Создаваемые таблицы |
| --- | --- |
| [`tenant/2026_10_01_150010_create_sys_workflow_intents.php`](../../core/workflow/database/migrations/tenant/2026_10_01_150010_create_sys_workflow_intents.php) | `sys_workflow_intents` |
| [`tenant/2026_10_01_150020_create_sys_workflow_approvals.php`](../../core/workflow/database/migrations/tenant/2026_10_01_150020_create_sys_workflow_approvals.php) | `sys_workflow_approvals` |
| [`tenant/2026_12_30_000130_add_executed_status_to_sys_workflow_approvals.php`](../../core/workflow/database/migrations/tenant/2026_12_30_000130_add_executed_status_to_sys_workflow_approvals.php) | — |

<details>
<summary>Связанные тесты (5)</summary>

- [`tests/Feature/Publication/AssembledPublishReleaseTest.php`](../../tests/Feature/Publication/AssembledPublishReleaseTest.php)
- [`tests/Feature/Tools/AssembledApprovalBatchExecutionTest.php`](../../tests/Feature/Tools/AssembledApprovalBatchExecutionTest.php)
- [`tests/Feature/Tools/CmsMcpAndCliTest.php`](../../tests/Feature/Tools/CmsMcpAndCliTest.php)
- [`tests/Feature/Tools/McpAiSecurityTest.php`](../../tests/Feature/Tools/McpAiSecurityTest.php)
- [`tests/Unit/Core/CorePackagesSmokeTest.php`](../../tests/Unit/Core/CorePackagesSmokeTest.php)

</details>

<!-- package-reference:end -->
