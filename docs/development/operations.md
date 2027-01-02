# Операции и доступ

[К списку задач](README.md) · [Контекст и транзакции](data.md)

## 7. Создать операцию

Пройдите путь `cms.page.get` от [ContentModule::operations()](../../packages/content/src/ContentModule.php) до [GetPageOperation](../../packages/content/src/Operations/GetPageOperation.php).

1. Опишите операцию одним классом с методом `handle()`. Верните класс из `operations()` модуля с `WithOperations`.

```php
#[Operation(id: 'cms.page.get', version: 'v2')]
#[ExposeRest(method: HttpMethod::GET, path: '/cms/pages/{nodeId}')]
#[RequiresPermission('cms.document.read')]
#[ExposeMcp('Reads a page draft or one of its revisions.')]
final readonly class GetPageOperation
{
    public function __construct(private DocumentRepository $documents) {}

    /** @return array<string, mixed> */
    public function handle(
        ExecutionContext $ctx,
        string $nodeId,
        ?string $locale = null,
        #[Input(min: 1)] ?int $revision = null,
    ): array {
```

2. Сигнатура и есть контракт входа. По ней строятся схема OpenAPI и MCP и проверка запроса ([OperationSignature](../../core/foundation/src/Invocation/Data/OperationSignature.php)).

| Параметр | Что получает |
| --- | --- |
| `string`, `int`, `float`, `bool`, `BackedEnum` | Поле запроса или параметр пути. Без значения по умолчанию поле обязательно |
| `?T` | Допускает `null` |
| `array` | Поле запроса. Нужен `#[Input(schema: ['type' => 'array', …])]` |
| `ExecutionContext`, `Principal`, `RequestContext` | Текущая область, вызывающий, сведения о запросе |
| Любой другой класс | Сервис из контейнера. Клиент не может передать его во входе |

Границы, перечень значений и описание задаёт [`#[Input]`](../../core/foundation/src/Invocation/Attributes/Input.php): `#[Input('Page size.', min: 1, max: 100)] int $limit = 50`. Необъявленное поле отклоняется. Параметр пути, которого нет в сигнатуре, останавливает сборку реестра.

3. Передайте работу сервису владельца. Схему ответа, категорию MCP, аудиторию и видимость полей задаёт необязательный [OperationSchema](../../core/foundation/src/Invocation/Attributes/OperationSchema.php). Вход в нём повторно не объявляется. Если форму входа нельзя выразить сигнатурой, реализуйте [OperationHandler](../../core/foundation/src/Invocation/Contracts/OperationHandler.php) и опишите `inputSchema`.
4. Для записи изучите [SavePageDraftOperation](../../packages/content/src/Operations/SavePageDraftOperation.php). Укажите `mutation: true` и политику идемпотентности. Согласуйте `expectedVersion`, `schemaRef`, `operationKey` и изменения с доменным сервисом. Проверьте устаревшую версию и повтор запроса отдельно. Изменение сигнатуры меняет отпечаток контракта: незавершённые повторы, начатые до обновления, завершите до него.
5. [Пересоберите реестры](composition.md). В приложении с привязанным `ExecutionContext` и действующим сотрудником проверьте вызов через [CLI](../../core/operations/src/Laravel/Commands/RunOperationCommand.php). Задайте `STAFF_ID` как UUID этого сотрудника в вашей оболочке.

```sh
scripts/run-qa.sh exec php artisan flex:op:run cms.page.list --principal-id="$STAFF_ID" --json
```

При `operations.context_required` проверьте загрузку контекста в CLI. Для воспроизводимого теста с подготовленными данными используйте [AssembledOperationParityTest](../../tests/Feature/Operations/AssembledOperationParityTest.php).

### Проверка небольшой операции без установки сайта

Начните с `tools/bin/ctx tests operations` и [теста локального вызова](../../tests/Feature/Operations/LocalFastReadDefaultDenyTest.php). Для модуля с нуля нужны `manifest()`, `WithOperations::operations()` и `WithPermissions::permissions()`. Держите ключ права в одной константе обработчика и используйте её в `#[RequiresPermission]` и списке модуля. Проверяйте ожидаемую строку независимо в тесте.

- В [тестовом реестре](../../core/operations/src/Testing/ModuleFixture.php) активируется только `example/notes`. Соберите дескриптор через `ModuleInventory` и `ModuleDiscoverer`. Установите состав до первого разрешения реестра. После смены состава начните новую область запроса.
- Отсутствие обработчика в каталоге пустой сборки и `404 module_unavailable` при выключении уже установленного модуля проверяются отдельно. На включённом вызовите операцию через шину с выдачей и без неё. Для отказа 403 проверяйте решение `AccessChecker`. Пустой список `abilities` у сотрудника не означает запрет.
- Для v2 явно оцените требуемую публикацию REST и аудиторию. Не открывайте новый канал только ради теста. Проверяйте вход и при прямом локальном исполнении. Встроенная проверка HTTP не покрывает все вызовы обработчика. Для нового права дополните пример [проверкой реальной выдачи](../../tests/Feature/Access/AssembledAuthorizationTest.php).

## 8. Открыть REST и проверить контракт

1. Для чтения страницы декларация `#[ExposeRest(method: HttpMethod::GET, path: '/cms/pages/{nodeId}')]` вместе с [настройками маршрутов](../../config/flex-operations.php) даёт `GET /api/v2/cms/pages/{nodeId}`. Объявите `nodeId` параметром `handle()`. Не дублируйте этот путь отдельным контроллером.
2. Выберите аудиторию. По умолчанию действует `OperationAudience::Admin`. Для публичного контракта укажите `audience: OperationAudience::Public`. Индекс `GET /api/v2/openapi.json` раскрывает только публичные пути. Разрешение на исполнение проверяется отдельно.
3. Запишите [снимок всех установленных контрактов](../../core/operations/src/OpenApi/Internal/Commands/WriteApiSnapshots.php) в новый каталог. Сравните с принятым образцом до его обновления. Параметр `--check` сверяет файлы без перезаписи, поэтому для проверки регрессии передайте каталог согласованной версии.
4. Протестируйте авторизованный запрос, отказ, неверный ввод и отсутствие административных путей в публичном документе.

```sh
scripts/run-qa.sh exec php artisan flex:operations:snapshot build/api-candidate
scripts/run-qa.sh pg tests/Feature/Operations/OpenApiSplitAndParityTest.php tests/Feature/Operations/AssembledOperationParityTest.php
```

## 9. Предоставить инструмент MCP

1. В том же классе добавьте `#[ExposeMcp('Описание для модели.')]`. Имя инструмента берётся из идентификатора операции, признаки чтения, разрушительности и идемпотентности из `#[Operation]`. Указывайте их явно только при отличии. Категорию `mcpCategory` задаёт схема. Пример для изменения черновика — `draft`.
2. Проверьте [фабрику CMS](../../packages/publication/src/Mcp/CmsMcpServerFactory.php) и [сервер MCP](../../core/tools/src/Mcp/McpServer.php). Для HTTP отправьте `tools/list` на `POST /mcp/v1` с токеном агента в `Authorization: Bearer …`. [Контроллер](../../packages/publication/src/Http/McpHttpController.php) получает идентичность из проверенного токена. Сеанс сотрудника и заголовки с идентификатором агента его не заменяют.
3. После обнаружения инструмента отправьте запрос JSON-RPC. Для тестового списка страниц тело выглядит так.

```json
{"jsonrpc":"2.0","id":2,"method":"tools/call","params":{"name":"cms.page.list","arguments":{}}}
```

4. Сопоставьте ответ с REST и CLI при одинаковой области и правах. В аудите проверьте идентификаторы клиента и делегирующего пользователя. Запрос без токена или с отозванным токеном должен получить 401. [AiAgentPolicyGuard](../../core/tools/src/Internal/AiAgentPolicyGuard.php) запрещает агенту, в частности, публикацию, удаление и управление секретами даже при повышенных правах делегирующего пользователя.

```sh
scripts/run-qa.sh pg tests/Feature/Tools/AssembledMcpHttpAuthTest.php tests/Feature/Tools/McpAiSecurityTest.php
```

## 10. Выдать и проверить права

1. Через `WithPermissions::permissions()` объявите точный ключ, например `cms.document.read`. [Источник разрешений](../../core/access/src/Sources/ModuleManifestPermissionSource.php) передаёт ключи в каталог AzGuard. Согласуйте ключ с атрибутом операции и парой «сущность, действие» в проверке доступа.
2. В авторизованной процедуре выдачи прав задайте сотрудника, панель и область. В примере `$azGuard` внедрён в сервис, `$staff` уже проверен, `$siteId` получен из текущего сайта. Класс `AssignmentScopeRef` находится в `AzGuard\Kernel\Identity`.

```php
$azGuard->panel('admin')->for($staff)
    ->grantPermission('cms.document.read', on: AssignmentScopeRef::of('site', $siteId));
```

3. Проверьте последовательность отказ → выдача → разрешение на выбранном сайте → отказ на соседнем сайте → отзыв. При отзыве повторите действие из уже открытой вкладки. Для токена агента дополнительно проверьте его собственные ограничения. Оставьте включёнными оба режима `enforce(true)` в [панели](../../app/Providers/Filament/AdminPanelProvider.php).

```sh
scripts/run-qa.sh pg tests/Feature/Access/AssembledAuthorizationTest.php tests/Feature/Filament/RevocationDuringOpenTabTest.php
```
