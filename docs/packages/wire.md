# Подписанные вызовы между узлами (Wire RPC)

[Все пакеты](README.md) · [`core/wire`](../../core/wire)

Определяет межузловой протокол, подпись, защиту от повторов и учёт команд. Маршрут операции выбирает [шина](operations.md). Для обычного прикладного вызова достаточно шины.

## Пример

При реализации транспорта соберите запрос через [`WireProtocol`](../../core/wire/src/WireProtocol.php) из проверенного контекста и описания операции.

```php
$request = $protocol->request(
    $operation, $context, $operationId, $idempotencyKey,
    $json, $deadlineMs, $traceparent,
);
```

## Типичная ошибка и защита

Повтор старого подписанного запроса конфликтует с защитой от повторов. Для повторной попытки формируйте свежий запрос и сохраняйте ключ идемпотентности исходной команды. Проверяйте полномочия на принимающей стороне.

## Стоимость

Канонизация JSON зависит от размера тела. При удалённом вызове учитывайте сетевую задержку и остаток общего срока исполнения, при записи — ещё и журнал команд.

<!-- package-reference:start -->

## Сведения из кода

| Что искать | Где смотреть |
| --- | --- |
| Composer | [`flexcms/wire`](../../core/wire/composer.json) · `foundation` · `library` |
| Провайдеры Laravel | — |
| Модуль Packman | — |
| Зависит от | [kernel](kernel.md) `2.0.0` |
| Нужен пакетам | [operations](operations.md), [outbox](outbox.md), [runtime](runtime.md) |
| Остальные требования | `ext-curl *`, `ext-hash *`, `ext-json *`, `ext-mbstring *`, `ext-pdo *`, `illuminate/database ^13.0`, `illuminate/routing ^13.0`, `php >=8.5 <8.7` |

### Интерфейсы

- `Client` · [`WireTransportInterface`](../../core/wire/src/Client/WireTransportInterface.php)
- `Server` · [`AuthorizerInterface`](../../core/wire/src/Server/AuthorizerInterface.php), [`EpochFenceReaderInterface`](../../core/wire/src/Server/EpochFenceReaderInterface.php)
- `Signing` · [`KeyRingInterface`](../../core/wire/src/Signing/KeyRingInterface.php), [`NonceReplayStoreInterface`](../../core/wire/src/Signing/NonceReplayStoreInterface.php)

### Хранение данных

Миграций в пакете нет.

<details>
<summary>Связанные тесты (8)</summary>

- [`tests/Acceptance/EcosystemUnificationAcceptanceTest.php`](../../tests/Acceptance/EcosystemUnificationAcceptanceTest.php)
- [`tests/Feature/Core/AssembledDistributedTest.php`](../../tests/Feature/Core/AssembledDistributedTest.php)
- [`tests/Feature/Core/PartitionedOutboxAndIntentPg17Test.php`](../../tests/Feature/Core/PartitionedOutboxAndIntentPg17Test.php)
- [`tests/Feature/Core/WireCommandStorePg17Test.php`](../../tests/Feature/Core/WireCommandStorePg17Test.php)
- [`tests/Unit/Core/CorePackagesSmokeTest.php`](../../tests/Unit/Core/CorePackagesSmokeTest.php)
- [`tests/Unit/Core/Operations/OperationBusTest.php`](../../tests/Unit/Core/Operations/OperationBusTest.php)
- [`tests/Unit/Core/Webhooks/WebhookSignerAndWireHardeningTest.php`](../../tests/Unit/Core/Webhooks/WebhookSignerAndWireHardeningTest.php)
- [`tests/Unit/Core/Wire/WireProtocolAndSigningTest.php`](../../tests/Unit/Core/Wire/WireProtocolAndSigningTest.php)

</details>

<!-- package-reference:end -->
