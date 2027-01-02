# CA-10. Оставить одного владельца запретов для ИИ и запасного контекста шины

**Приоритет:** P2. **Зависимости:** нет. **Владелец:** `core/operations`.

## Доказательство

- Семь запретов для ИИ-агента записаны дважды: закрытый `AI_FORBIDDEN_ACTIONS` в [`OperationBus`](../../../core/operations/src/OperationBus.php) и `FORBIDDEN_CATEGORIES` в [`AiAgentPolicyGuard`](../../../core/tools/src/Internal/AiAgentPolicyGuard.php). Новый запрет легко добавить только в один список.
- **Две проверки сравнивают разное и обе нужны.** Шина смотрит ID и право операции, guard смотрит объявленную категорию MCP. Объединять нужно список, а не проверки.
- Параметр `aiPolicyCheck` позволяет заменить запрет шины замыканием. В `core`, `packages` и `app` его никто не передаёт.
- Запасной `ExecutionContext` с нулевым `restoreEpoch` собран дважды: в [`OperationBusInvokerAdapter`](../../../core/operations/src/Bus/OperationBusInvokerAdapter.php) и [`OperationBusRegistrar`](../../../core/operations/src/Laravel/OperationBusRegistrar.php). Приложение всегда передаёт `contextResolver`, вариант адаптера там не работает.

## Минимальное изменение

1. Сделать константу шины публичной. `FORBIDDEN_CATEGORIES` ссылается на неё. Зависимость `tools → operations` уже есть.
2. Удалить `aiPolicyCheck`. Это сужает API и убирает способ обойти запрет.
3. Сделать `contextResolver` обязательным в адаптере, удалить его вариант по умолчанию.
4. Запасной контекст в регистраторе не трогать. Сначала тестом `platform-core` выяснить, когда он срабатывает, и решить, должен ли вызов без контекста завершаться отказом.

**Эффект (оценка):** −40…−50 строк, −2 необязательных параметра. SQL прежний.

**Потребители:** CLI, REST, MCP. Внешние вызовы конструкторов с именованными аргументами.

**Риски.** Ослабление запрета при перестановке проверок. Порядок проверок не менять.

## Приёмка

- Для каждого запрета и обоих каналов агент получает 403 до обработчика и до ключа идемпотентности. Сотрудник с правом не ограничен.
- Добавление запрета в один список меняет обе проверки.
- `scripts/run-qa.sh pg tests/Feature/Tools/McpAiSecurityTest.php tests/Feature/Operations tests/Feature/OperationParityTest.php`, затем `exec vendor/bin/phpunit tests/Arch`

**Миграция:** отметить удалённые параметры как несовместимое изменение. **Откат:** revert.
