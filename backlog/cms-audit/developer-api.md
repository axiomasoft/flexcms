# Синтаксис для разработчика

[Обзор](README.md) · [Что сделано](done.md) · [Повторное использование](reuse.md)

## Как выглядит код сейчас

**Операция.** Один класс даёт CLI, REST, MCP, схему и проверку ввода.

```php
#[Operation(id: 'cms.page.list', version: 'v2')]
#[ExposeRest(method: HttpMethod::GET, path: '/cms/pages')]
#[RequiresPermission('cms.document.read')]
final readonly class ListPagesOperation
{
    public function __construct(private DocumentRepository $documents) {}

    public function handle(ExecutionContext $ctx, ?string $locale = null, #[Input(min: 1, max: 500)] int $limit = 100): array
```

**Событие.** Класс, публикация, подписчик.

```php
#[StoredEvent('forms.submission.received')]
final readonly class SubmissionReceived { public function __construct(public string $submissionId, public string $formId, public string $formHandle, public string $submittedAt, public string $actorKind = 'guest', public string $actorId = 'guest', public ?string $restoreEpoch = null) {} }

$this->outbox->publish($connection, $scope, new SubmissionReceived($id, $formId, $handle, $submittedAtIso));

public function handle(ExecutionContext $context, SubmissionReceived $event): void
```

**Блок.**

```php
return Block::make('studio.price-table')->fields(
    Field::text('heading', max: 120)->required(),
    Field::choice('columns', ['2', '3', '4'])->default('3'),
);
```

**Публикация.** Указывается только изменение.

```php
$manager->publishChanges($scope, $staff, new ChangeSet($baseReleaseNo, [$pageId => ['ru' => 3]]), $sessionId);
```

**Сервис.** Если зависимости — интерфейсы с привязкой и обычные классы, регистрация не нужна.

## Правила для новых методов

Каждое правило взято из ошибки, найденной в этой работе.

1. **Вызывающий называет только своё решение.** Значение, которое одинаково вычисляют два вызывающих, вычисляет владелец. Тему и сборку по умолчанию повторяли в семи местах, и в двух они были неверны.
2. **Умолчание означает «как сейчас».** Литерал вроде `'agency'` или `'b1'` в сигнатуре запрещён: он молча заменяет состояние сайта.
3. **Сигнатура — единственный договор.** Не держать рядом массив схемы, описание и ручной разбор.
4. **Больше семи параметров у публичного метода** — повод найти объект предметной области. Не собирать безымянный `Options` ради счётчика.
5. **Необязательная зависимость проверяется на обе ветки.** Контейнер Laravel подставляет `null`, если класс не привязан явно. Так события выпуска один раз исчезли без ошибки.
6. **Тест проходит путь приложения.** Заглушка на месте проверяемого шага скрыла три дефекта расписания.

## Где вызов ещё неудобен

В `core` и `packages` **80 публичных методов с восемью и более параметрами**, без конструкторов. Большая часть — протоколы и установка, их вызывает один класс. Разработчику сайта и модуля мешают только эти:

| Сейчас | Предложение | Задача |
|---|---|---|
| `DocumentManager::create`, 13 параметров, 3 рабочих вызова из Bundle | Выполнено: `create(ExecutionContext $ctx, NewDocument $document)` | [done.md](done.md) |
| `SubmitFormOperation::handle`, 8, и второй фасад `FormManager::submit`, 6 | Выполнено: одна `FormEntry` с полезной нагрузкой, ключом и отправителем | [done.md](done.md) |
| `FormsRepository::createForm`, 9 | Выполнено: `NewForm` | [done.md](done.md) |
| `SavePageDraftOperation::handle`, 8 | Оставить: это входной договор REST и MCP | — |
| `ChatManager::openThread`, 8 | `ThreadRequest`, если появится второй вызывающий | CA-16 |
| `CascadeSettingsStore::put`, 11 | Выполнено: `SettingsScope` вместо набора идентификаторов | [done.md](done.md) |
| `ChangeSet::$baseGeneration` и `$baseReleaseNo` | Выполнено: одно имя `baseReleaseNo` | [done.md](done.md) |
| `SaveDraft::handle`, `SealRevision::handle`: три массива значений | Выполнено: передавать `EffectiveValues` | [done.md](done.md) |

Методы восстановления, схемы, RLS и outbox не упрощать ради числа: каждый параметр там участвует в проверке.

## Что можно отдать Laravel

Проверено по установленному исходнику Laravel 13.50. Документация в сети из среды недоступна.

| Своё | Встроенное | Решение |
|---|---|---|
| Ручные фабрики в провайдерах | Автосборка, `bindIf`, контекстные привязки | **Делать дальше**, [CA-17](tasks/CA-17-container.md) |
| `app()->bound()`, 49 вызовов, `app(X::class)`, 93 | Внедрение в `boot()` Livewire и в метод действия Filament | **Делать**, CA-17 |
| `SubmissionRateLimiter` | `RateLimiter` уже внутри. `attempt()` короче на 4 строки | По пути |
| `CurlWebhookTransport`, 190 строк | HTTP-клиент | **Нет.** Класс закрепляет проверенный адрес, отключает прокси и сверяет адрес соединения. Клиент потребует тех же опций curl и не сократит проверки |
| `SignedCursorCodec`, 322 строки | `cursorPaginate()` | **Нет.** Курсор Laravel не подписан и не связан с сайтом и фильтрами |
| `pg_advisory`, 21 файл | `Cache::lock()` | **Нет.** Блокировка базы заканчивается вместе с транзакцией |
| `OutboxEventProcessor` | Очереди и `ShouldDispatchAfterCommit` | **Нет.** Событие после фиксации теряется при падении процесса |
| `EqualJitterBackoff` | `retry()` | **Нет.** Задержка хранится в строке и переживает процесс |
| `HttpTransport` установщика | HTTP-клиент | **Нет.** Установщик работает до появления `vendor` |
