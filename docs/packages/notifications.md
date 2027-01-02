# Входящие сообщения и доставка (Notifications)

[Все пакеты](README.md) · [`core/notifications`](../../core/notifications)

Управляет уведомлениями получателей, статусом чтения, предпочтениями и сводками. Способ доставки подключается через `NotificationChannelDriver`, событие предметной области формирует исходный модуль.

## Пример

Запросите страницу входящих через [`NotificationCenter`](../../core/notifications/src/Inbox/Contracts/NotificationCenter.php) с проверенным контекстом получателя.

```php
$page = $notifications->inbox($notificationContext, $query);
```

## Типичная ошибка и защита

Подмена адресата в фильтре раскрывает чужие сообщения. Привязывайте адресата к проверенному субъекту и применяйте политику и при чтении, и при отметке о прочтении. Внешнему каналу передавайте только необходимые поля.

## Стоимость

Отдельные каналы и число получателей увеличивают объём очереди. Следите за повторами и сроком хранения доставок, объединяйте подходящие сообщения в сводки.

<!-- package-reference:start -->

## Сведения из кода

| Что искать | Где смотреть |
| --- | --- |
| Composer | [`flexcms/notifications`](../../core/notifications/composer.json) · `platform` · `module` |
| Провайдеры Laravel | [`Flex\Notifications\NotificationsServiceProvider`](../../core/notifications/src/NotificationsServiceProvider.php) |
| Модуль Packman | [`Flex\Notifications\NotificationsModule`](../../core/notifications/src/NotificationsModule.php) |
| Префикс модуля | `ntf` |
| Фасеты | `WithSchema` |
| Зависит от | [foundation](foundation.md) `^2.0` |
| Нужен пакетам | [forms](forms.md) |
| Остальные требования | `axiomasoft/packman ^0.1`, `axiomasoft/packman-modules ^0.1.1`, `axiomasoft/packman-schema ^0.1`, `laravel/framework ^13.0`, `php >=8.5 <8.7`, `psr/clock ^1.0` |
| Конфигурация | [`flex-notifications.php`](../../core/notifications/config/flex-notifications.php) |
| Artisan | [`flex:notifications:prune`](../../core/notifications/src/Runtime/Internal/Commands/PruneNotifications.php), [`flex:notifications:sweep`](../../core/notifications/src/Runtime/Internal/Commands/SweepNotificationDeliveries.php) |

### Интерфейсы

- `Delivery` · [`DeliveryExecution`](../../core/notifications/src/Delivery/Contracts/DeliveryExecution.php), [`NotificationChannelDriver`](../../core/notifications/src/Delivery/Contracts/NotificationChannelDriver.php), [`RecipientResolver`](../../core/notifications/src/Delivery/Contracts/RecipientResolver.php)
- `Digest` · [`DigestBuilder`](../../core/notifications/src/Digest/Contracts/DigestBuilder.php)
- `Inbox` · [`NotificationCenter`](../../core/notifications/src/Inbox/Contracts/NotificationCenter.php), [`NotificationPolicy`](../../core/notifications/src/Inbox/Contracts/NotificationPolicy.php)
- `Preferences` · [`PreferenceRepository`](../../core/notifications/src/Preferences/Contracts/PreferenceRepository.php)

### Хранение данных

| Миграция | Создаваемые таблицы |
| --- | --- |
| [`tenant/2026_10_01_110010_create_ntf_notifications.php`](../../core/notifications/database/migrations/tenant/2026_10_01_110010_create_ntf_notifications.php) | `ntf_notifications` |
| [`tenant/2026_10_01_110020_create_ntf_deliveries.php`](../../core/notifications/database/migrations/tenant/2026_10_01_110020_create_ntf_deliveries.php) | `ntf_deliveries` |
| [`tenant/2026_10_01_110030_create_ntf_recipient_state.php`](../../core/notifications/database/migrations/tenant/2026_10_01_110030_create_ntf_recipient_state.php) | `ntf_recipient_state` |
| [`tenant/2026_10_01_110040_create_ntf_digest_runs.php`](../../core/notifications/database/migrations/tenant/2026_10_01_110040_create_ntf_digest_runs.php) | `ntf_digest_runs` |
| [`tenant/2026_10_01_110050_create_ntf_digest_items.php`](../../core/notifications/database/migrations/tenant/2026_10_01_110050_create_ntf_digest_items.php) | `ntf_digest_items` |
| [`tenant/2026_10_01_110060_add_ntf_deliveries_digest_run_fk.php`](../../core/notifications/database/migrations/tenant/2026_10_01_110060_add_ntf_deliveries_digest_run_fk.php) | — |
| [`tenant/2026_10_01_110070_add_ntf_notifications_retention.php`](../../core/notifications/database/migrations/tenant/2026_10_01_110070_add_ntf_notifications_retention.php) | — |
| [`tenant/2026_10_01_110995_add_lookup_indexes.php`](../../core/notifications/database/migrations/tenant/2026_10_01_110995_add_lookup_indexes.php) | — |

<details>
<summary>Связанные тесты (4)</summary>

- [`tests/Feature/Core/AmbientContextIsolationTest.php`](../../tests/Feature/Core/AmbientContextIsolationTest.php)
- [`tests/Feature/Core/AssembledOutboxDeliveryTest.php`](../../tests/Feature/Core/AssembledOutboxDeliveryTest.php)
- [`tests/Feature/Core/EditionCompositionBindingsTest.php`](../../tests/Feature/Core/EditionCompositionBindingsTest.php)
- [`tests/Feature/Forms/FormIdempotencyAndRetentionTest.php`](../../tests/Feature/Forms/FormIdempotencyAndRetentionTest.php)

</details>

<!-- package-reference:end -->
