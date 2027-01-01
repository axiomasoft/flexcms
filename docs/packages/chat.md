# Каналы и сообщения сайта (Chat)

[Все пакеты](README.md) · [`packages/chat`](../../packages/chat)

Связывает сайт с пространством Chatom, подключает виджет и административные действия. Записи каналов и сообщений проходят через шлюз Chatom. Связь с сайтом принадлежит этому пакету.

## Пример

Получите доступные пользователю каналы поддержки через [`ChatGateway`](../../packages/chat/src/Contracts/ChatGateway.php) после разрешения пространства и проверки прав.

```php
$page = $gateway->listChannels($space, $viewer, 'support', $cursor, 25);
```

## Типичная ошибка и защита

Переданный клиентом ID канала не подтверждает членство. Сверяйте пространство с сайтом, а автора сообщения — с текущим субъектом. Для модерации проверяйте отдельное разрешение.

## Стоимость

Ограничивайте размер страницы истории. Запрос списка каналов с последующей загрузкой полной истории каждого канала быстро увеличит число обращений к шлюзу.

<!-- package-reference:start -->

## Сведения из кода

| Что искать | Где смотреть |
| --- | --- |
| Composer | [`flexcms/chat`](../../packages/chat/composer.json) · `cms` · `module` |
| Провайдеры Laravel | [`Flex\Chat\ChatServiceProvider`](../../packages/chat/src/ChatServiceProvider.php) |
| Модуль Packman | [`Flex\Chat\ChatModule`](../../packages/chat/src/ChatModule.php) |
| Префикс модуля | `cht` |
| Фасеты | `WithBlocks`, `WithPanelContributions`, `WithPermissions`, `WithSchema` |
| Права | `chat.read`, `chat.write`, `chat.moderate` |
| Зависит от | [access](access.md) `^2.0`, [foundation](foundation.md) `^2.0`, [panels](panels.md) `^2.0`, [schema](schema.md) `^2.0` |
| Нужен пакетам | — |
| Остальные требования | `axiomasoft/azguard-filament ^2.0`, `axiomasoft/chatom ^1.0`, `axiomasoft/chatom-attachments ^1.0`, `axiomasoft/chatom-forum ^1.0`, `axiomasoft/chatom-poll ^1.0`, `axiomasoft/chatom-voice-message ^1.0`, `axiomasoft/chatom-webhooks ^1.0`, `axiomasoft/packman ^0.1`, `axiomasoft/packman-modules ^0.1`, `axiomasoft/packman-schema ^0.1`, `filament/filament ^5.0`, `php >=8.5 <8.7` |
| Конфигурация | [`chat.php`](../../packages/chat/config/chat.php), [`flexcms-chat`](../../packages/chat/src/Config/ChatConfigSection.php) |
| Блоки | [`ChatWidget`](../../packages/chat/blocks/ChatWidget/Definition.php) |

### Интерфейсы

- `Contracts` · [`ChatCapabilities`](../../packages/chat/src/Contracts/ChatCapabilities.php), [`ChatGateway`](../../packages/chat/src/Contracts/ChatGateway.php)

### Хранение данных

| Миграция | Создаваемые таблицы |
| --- | --- |
| [`2026_12_26_000100_create_cht_site_spaces.php`](../../packages/chat/database/migrations/2026_12_26_000100_create_cht_site_spaces.php) | `cht_site_spaces` |

<details>
<summary>Связанные тесты (10)</summary>

- [`tests/Acceptance/EcosystemUnificationAcceptanceTest.php`](../../tests/Acceptance/EcosystemUnificationAcceptanceTest.php)
- [`tests/Acceptance/Journey/PlatformEndToEndJourneysTest.php`](../../tests/Acceptance/Journey/PlatformEndToEndJourneysTest.php)
- [`tests/Arch/AuthorizationStrictnessArchTest.php`](../../tests/Arch/AuthorizationStrictnessArchTest.php)
- [`tests/Feature/Chat/ChatAuditFixesTest.php`](../../tests/Feature/Chat/ChatAuditFixesTest.php)
- [`tests/Feature/Chat/ChatModuleBoundaryTest.php`](../../tests/Feature/Chat/ChatModuleBoundaryTest.php)
- [`tests/Feature/Chat/ChatStandaloneTest.php`](../../tests/Feature/Chat/ChatStandaloneTest.php)
- [`tests/Feature/Filament/AdminPanelPluginArchitectureTest.php`](../../tests/Feature/Filament/AdminPanelPluginArchitectureTest.php)
- [`tests/Feature/Filament/AdminPanelProgressiveDisclosureTest.php`](../../tests/Feature/Filament/AdminPanelProgressiveDisclosureTest.php)
- [`tests/Feature/Filament/AdminPanelSmokeTest.php`](../../tests/Feature/Filament/AdminPanelSmokeTest.php)
- [`tests/Unit/Chat/SiteChatContextTest.php`](../../tests/Unit/Chat/SiteChatContextTest.php)

</details>

<!-- package-reference:end -->
