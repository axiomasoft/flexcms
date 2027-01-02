# Приём заявок и обратная связь (Forms)

[Все пакеты](README.md) · [`packages/forms`](../../packages/forms)

Выводит контактный блок, принимает и хранит ответы, передаёт событие подписчикам и применяет срок хранения. Доставку сообщений выполняют [Notifications](notifications.md) и [Webhooks](webhooks.md).

## Пример

Для разрешённой страницы передайте формирование ответа в [`PresentForm`](../../packages/forms/src/PresentForm.php). Если на ней есть контактная форма, подключится браузерная защита.

```php
$response = $forms->respond($site, $pageView, $next);
```

## Типичная ошибка и защита

Повтор HTTP-запроса может дублировать заявку. Сохраняйте ключ идемпотентности, проверяйте разрешение на отправку и лимиты. Не помещайте персональный токен формы или CSRF в общий кэш.

## Стоимость

Обычная страница без формы не требует запуска сессии этим обработчиком. Для форм отдельно измеряйте запись заявки, очередь доставки и накопление ответов до удаления.

<!-- package-reference:start -->

## Сведения из кода

| Что искать | Где смотреть |
| --- | --- |
| Composer | [`flexcms/forms`](../../packages/forms/composer.json) · `cms` · `module` |
| Провайдеры Laravel | [`Flex\Forms\FormsServiceProvider`](../../packages/forms/src/FormsServiceProvider.php) |
| Модуль Packman | [`Flex\Forms\FormsModule`](../../packages/forms/src/FormsModule.php) |
| Префикс модуля | `frm` |
| Фасеты | `WithBlocks`, `WithEvents`, `WithOperations`, `WithPanelContributions`, `WithPermissions`, `WithRoutes`, `WithSchema` |
| Права | `forms.read`, `forms.manage`, `submissions.read`, `submissions.delete` |
| Публикует | `forms.submission.received.v1` |
| Обработчики | `DeliverFormSubmissionConsumer` |
| Маршрут модуля | `POST /api/v1/forms/{handle}/submit` |
| Зависит от | [access](access.md) `^2.0`, [content](content.md) `self.version`, [foundation](foundation.md) `^2.0`, [kernel](kernel.md) `^2.0`, [notifications](notifications.md) `^2.0`, [operations](operations.md) `^2.0`, [outbox](outbox.md) `^2.0`, [panels](panels.md) `^2.0`, [publication](publication.md) `self.version`, [render](render.md) `self.version`, [scheduler](scheduler.md) `^2.0`, [sdk](sdk.md) `^2.0`, [site](site.md) `self.version`, [webhooks](webhooks.md) `^2.0` |
| Нужен пакетам | [bundle](bundle.md) |
| Остальные требования | `axiomasoft/packman ^0.1`, `axiomasoft/packman-modules ^0.1`, `axiomasoft/packman-schema ^0.1`, `filament/filament ^5.0`, `php >=8.5 <8.7` |
| Конфигурация | [`flexcms.forms`](../../packages/forms/src/Config/FormsConfigSection.php) |
| Файлы Events | [`DeliverFormSubmissionConsumer`](../../packages/forms/src/Events/DeliverFormSubmissionConsumer.php), [`SubmissionReceived`](../../packages/forms/src/Events/SubmissionReceived.php) |
| Блоки | [`Contact`](../../packages/forms/blocks/Contact/Definition.php) |

### Операции

| ID | ExposeRest | ExposeMcp | RequiresPermission |
| --- | --- | --- | --- |
| [`forms.submit`](../../packages/forms/src/Operations/SubmitFormOperation.php) | — | — | — |

### Хранение данных

| Миграция | Создаваемые таблицы |
| --- | --- |
| [`2026_12_30_000400_create_frm_tables.php`](../../packages/forms/database/migrations/2026_12_30_000400_create_frm_tables.php) | `frm_forms`, `frm_submissions` |

<details>
<summary>Связанные тесты (16)</summary>

- [`tests/Acceptance/Journey/PlatformEndToEndJourneysTest.php`](../../tests/Acceptance/Journey/PlatformEndToEndJourneysTest.php)
- [`tests/Arch/AuthorizationStrictnessArchTest.php`](../../tests/Arch/AuthorizationStrictnessArchTest.php)
- [`tests/Feature/Access/AssembledAuthorizationTest.php`](../../tests/Feature/Access/AssembledAuthorizationTest.php)
- [`tests/Feature/Access/SecurityHardeningRegressionTest.php`](../../tests/Feature/Access/SecurityHardeningRegressionTest.php)
- [`tests/Feature/Bundle/AssembledBundleImportTest.php`](../../tests/Feature/Bundle/AssembledBundleImportTest.php)
- [`tests/Feature/Bundle/SiteBundleRoundTripTest.php`](../../tests/Feature/Bundle/SiteBundleRoundTripTest.php)
- [`tests/Feature/Core/AssembledOutboxDeliveryTest.php`](../../tests/Feature/Core/AssembledOutboxDeliveryTest.php)
- [`tests/Feature/Core/AssembledWebhookOutboxTest.php`](../../tests/Feature/Core/AssembledWebhookOutboxTest.php)
- [`tests/Feature/Filament/AdminPanelPluginArchitectureTest.php`](../../tests/Feature/Filament/AdminPanelPluginArchitectureTest.php)
- [`tests/Feature/Filament/AdminPanelProgressiveDisclosureTest.php`](../../tests/Feature/Filament/AdminPanelProgressiveDisclosureTest.php)
- [`tests/Feature/Filament/AdminPanelSmokeTest.php`](../../tests/Feature/Filament/AdminPanelSmokeTest.php)
- [`tests/Feature/Forms/FormIdempotencyAndRetentionTest.php`](../../tests/Feature/Forms/FormIdempotencyAndRetentionTest.php)
- [`tests/Feature/Modules/ModuleCompilationOfflineTest.php`](../../tests/Feature/Modules/ModuleCompilationOfflineTest.php)
- [`tests/Unit/Core/Outbox/StoredEventTest.php`](../../tests/Unit/Core/Outbox/StoredEventTest.php)
- [`tests/Unit/Core/Panels/PanelContributionRegistryTest.php`](../../tests/Unit/Core/Panels/PanelContributionRegistryTest.php)
- [`tests/Unit/Forms/PresentFormTest.php`](../../tests/Unit/Forms/PresentFormTest.php)

</details>

<!-- package-reference:end -->
