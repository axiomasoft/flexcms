# Исходящие уведомления по HTTP (Webhooks)

[Все пакеты](README.md) · [`core/webhooks`](../../core/webhooks)

Хранит подписки и попытки доставки, формирует полезную нагрузку, подпись и повторную отправку. Назначение внешнего события определяет модуль-источник.

## Пример

Перед отправкой проверьте адрес через [`WebhookEgressPolicy`](../../core/webhooks/src/Contracts/WebhookEgressPolicy.php). При отказе прервите попытку до обращения к транспорту.

```php
$permitted = $policy->allows($scope, $destination);
```

[WebhookReplay::rangeOrdering](../../core/webhooks/src/Internal/WebhookReplay.php) описывает [локальный порядок курсора](operations.md). Поля выбирает владелец запроса. Реестр проверяет структуру, типы и последний уникальный ключ. При изменении порядка или типов задайте новую версию и сверьте сортировку SQL, условие продолжения, значения курсора и верхнюю границу в `WebhookReplay::range`. У истории свой запрос в [WebhookManagement::deliveries](../../core/webhooks/src/Internal/WebhookManagement.php). Реальные полномочия повторной отправки остаются в декларациях операций. В ApiDiscoveryTest проверьте канонический порядок и последний ключ, в WebhooksHardeningPg17Test — одинаковое время, смену клиента и несовместимую версию.

## Типичная ошибка и защита

Проверка URL только при создании подписки пропускает изменения адреса. Повторяйте её перед каждой попыткой, включая ручную повторную отправку. Подписывайте точные отправляемые байты, скрывайте ключи и лишние поля.

## Стоимость

Тайм-ауты и повторы медленных получателей занимают работников. Следите за числом попыток, размером очереди и долей доставок, отложенных из-за сбоев адресата.

<!-- package-reference:start -->

## Сведения из кода

| Что искать | Где смотреть |
| --- | --- |
| Composer | [`flexcms/webhooks`](../../core/webhooks/composer.json) · `platform` · `module` |
| Провайдеры Laravel | [`Flex\Webhooks\WebhooksServiceProvider`](../../core/webhooks/src/WebhooksServiceProvider.php) |
| Модуль Packman | [`Flex\Webhooks\WebhooksModule`](../../core/webhooks/src/WebhooksModule.php) |
| Префикс модуля | `whk` |
| Фасеты | `WithSchema` |
| Зависит от | [foundation](foundation.md) `^2.0`, [kernel](kernel.md) `^2.0`, [operations](operations.md) `^2.0`, [outbox](outbox.md) `^2.0` |
| Нужен пакетам | [forms](forms.md) |
| Остальные требования | `axiomasoft/packman ^0.1`, `axiomasoft/packman-modules ^0.1.1`, `axiomasoft/packman-schema ^0.1`, `ext-filter *`, `illuminate/auth ^13.0`, `illuminate/console ^13.0`, `illuminate/contracts ^13.0`, `illuminate/database ^13.0`, `illuminate/http ^13.0`, `illuminate/support ^13.0`, `illuminate/validation ^13.0`, `php >=8.5 <8.7`, `psr/clock ^1.0` |
| Конфигурация | [`flex-webhooks.php`](../../core/webhooks/config/flex-webhooks.php) |
| Artisan | [`flex:webhooks:deliver`](../../core/webhooks/src/Internal/Commands/DeliverWebhooks.php), [`flex:webhooks:prune`](../../core/webhooks/src/Internal/Commands/PruneWebhooks.php) |

### Интерфейсы

- `Contracts` · [`WebhookDeliveryStore`](../../core/webhooks/src/Contracts/WebhookDeliveryStore.php), [`WebhookEgressPolicy`](../../core/webhooks/src/Contracts/WebhookEgressPolicy.php), [`WebhookHttpTransport`](../../core/webhooks/src/Contracts/WebhookHttpTransport.php), [`WebhookPayloadProjector`](../../core/webhooks/src/Contracts/WebhookPayloadProjector.php), [`WebhookProviderLookup`](../../core/webhooks/src/Contracts/WebhookProviderLookup.php), [`WebhookSigner`](../../core/webhooks/src/Contracts/WebhookSigner.php), [`WebhookSubscriptionStore`](../../core/webhooks/src/Contracts/WebhookSubscriptionStore.php)

### Хранение данных

| Миграция | Создаваемые таблицы |
| --- | --- |
| [`tenant/2026_10_01_060010_create_sys_api_webhook_subscriptions.php`](../../core/webhooks/database/migrations/tenant/2026_10_01_060010_create_sys_api_webhook_subscriptions.php) | `sys_api_webhook_subscriptions` |
| [`tenant/2026_10_01_060020_create_sys_api_webhook_deliveries.php`](../../core/webhooks/database/migrations/tenant/2026_10_01_060020_create_sys_api_webhook_deliveries.php) | `sys_api_webhook_deliveries` |
| [`tenant/2026_10_01_060030_create_sys_api_webhook_attempts.php`](../../core/webhooks/database/migrations/tenant/2026_10_01_060030_create_sys_api_webhook_attempts.php) | `sys_api_webhook_attempts` |
| [`tenant/2026_12_31_060040_scope_sys_api_webhook_subscriptions.php`](../../core/webhooks/database/migrations/tenant/2026_12_31_060040_scope_sys_api_webhook_subscriptions.php) | — |

<details>
<summary>Связанные тесты (6)</summary>

- [`tests/Feature/Access/SecurityHardeningRegressionTest.php`](../../tests/Feature/Access/SecurityHardeningRegressionTest.php)
- [`tests/Feature/Core/AssembledWebhookOutboxTest.php`](../../tests/Feature/Core/AssembledWebhookOutboxTest.php)
- [`tests/Feature/Core/WebhooksHardeningPg17Test.php`](../../tests/Feature/Core/WebhooksHardeningPg17Test.php)
- [`tests/Feature/Forms/FormIdempotencyAndRetentionTest.php`](../../tests/Feature/Forms/FormIdempotencyAndRetentionTest.php)
- [`tests/Unit/Core/CoreStandardizationTest.php`](../../tests/Unit/Core/CoreStandardizationTest.php)
- [`tests/Unit/Core/Webhooks/WebhookSignerAndWireHardeningTest.php`](../../tests/Unit/Core/Webhooks/WebhookSignerAndWireHardeningTest.php)

</details>

<!-- package-reference:end -->
