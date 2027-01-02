# Метаданные ревизий и перенаправления (SEO)

[Все пакеты](README.md) · [`packages/seo`](../../packages/seo)

Добавляет настройки и поля SEO. Для страниц значение хранится в `PageBody.seo` у [Content](content.md), отдельные метаданные других сущностей — в `seo_meta_revisions`. Маршрутами перенаправлений управляет [Publication](publication.md).

## Пример

Для сущности вне документов CMS прочитайте метаданные зафиксированной ревизии через [`SeoMetaRepository`](../../packages/seo/src/Repositories/SeoMetaRepository.php).

```php
$meta = $repository->findRevision($site, $entityType, $entityId, $locale, $revision);
```

## Типичная ошибка и защита

Попытку хранить `content.document` в этом репозитории код отклонит. Используйте операции владельца документа. Для остальных сущностей проверяйте право редактирования и `expectedVersion` при сохранении черновика.

## Редактор страницы

Для документа CMS [SeoMetaTabSlot](../../packages/seo/src/Admin/SeoMetaTabSlot.php) читает `SlotState` из `hostData['pageSeo']` при открытии и обновлении редактора. Значения и версия получены из одного снимка формы. Самостоятельная загрузка без него обращается к SavePageSeoOperation. Права на собственные поля страницы определяет `cms.document.write`, вкладка дополнительно проверяет `seo.meta.edit`. Передача заголовка длиннее 255 или описания длиннее 2 000 символов через операцию SEO теперь возвращает `invalid_seo`. Слот разрешает очистку через null.

В [PageSeoInput](../../packages/content/src/Editing/PageSeoInput.php) сопоставлены правила двух входов. Ключ повтора привязан к переданным полям. Добавление даже неизменённого значения к уже принятой команде даёт `idempotency_conflict`. На стыке версий старый хеш итогового SEO нельзя использовать как подтверждение нового запроса. Перечитайте документ и сверьте значения до нового сохранения.

## Стоимость

Каждое отдельное чтение обращается к хранилищу. При массовом аудите учитывайте число локалей и ревизий, ограничивайте размер обрабатываемой выборки.

<!-- package-reference:start -->

## Сведения из кода

| Что искать | Где смотреть |
| --- | --- |
| Composer | [`flexcms/seo`](../../packages/seo/composer.json) · `cms` · `module` |
| Провайдеры Laravel | [`Flex\Seo\SeoServiceProvider`](../../packages/seo/src/SeoServiceProvider.php) |
| Модуль Packman | [`Flex\Seo\SeoModule`](../../packages/seo/src/SeoModule.php) |
| Префикс модуля | `seo` |
| Фасеты | `WithOperations`, `WithPanelContributions`, `WithPermissions`, `WithSchema` |
| Права | `seo.settings.manage`, `seo.meta.edit` |
| Зависит от | [access](access.md) `^2.0`, [admin-kit](admin-kit.md) `^2.0`, [content](content.md) `self.version`, [foundation](foundation.md) `^2.0`, [panels](panels.md) `^2.0`, [publication](publication.md) `self.version`, [sdk](sdk.md) `^2.0`, [site](site.md) `self.version` |
| Нужен пакетам | — |
| Остальные требования | `axiomasoft/packman ^0.1`, `axiomasoft/packman-modules ^0.1`, `axiomasoft/packman-schema ^0.1`, `filament/filament ^5.0`, `php >=8.5 <8.7` |

### Операции

| ID | ExposeRest | ExposeMcp | RequiresPermission |
| --- | --- | --- | --- |
| [`seo.redirect.upsert`](../../packages/seo/src/Operations/ManageSeoRedirectOperation.php) | — | — | — |
| [`seo.meta.update`](../../packages/seo/src/Operations/UpdateSeoMetaOperation.php) | — | — | — |

### Хранение данных

| Миграция | Создаваемые таблицы |
| --- | --- |
| [`2026_12_31_000100_create_seo_meta_revisions.php`](../../packages/seo/database/migrations/2026_12_31_000100_create_seo_meta_revisions.php) | `seo_meta_revisions` |

<details>
<summary>Связанные тесты (10)</summary>

- [`tests/Acceptance/EcosystemUnificationAcceptanceTest.php`](../../tests/Acceptance/EcosystemUnificationAcceptanceTest.php)
- [`tests/Arch/AuthorizationStrictnessArchTest.php`](../../tests/Arch/AuthorizationStrictnessArchTest.php)
- [`tests/Feature/Access/AssembledAuthorizationEnforcementTest.php`](../../tests/Feature/Access/AssembledAuthorizationEnforcementTest.php)
- [`tests/Feature/Core/EditionCompositionBindingsTest.php`](../../tests/Feature/Core/EditionCompositionBindingsTest.php)
- [`tests/Feature/Filament/AdminPanelProgressiveDisclosureTest.php`](../../tests/Feature/Filament/AdminPanelProgressiveDisclosureTest.php)
- [`tests/Feature/Filament/SettingsClusterSearchTest.php`](../../tests/Feature/Filament/SettingsClusterSearchTest.php)
- [`tests/Feature/Seo/SeoRevisionIsolationTest.php`](../../tests/Feature/Seo/SeoRevisionIsolationTest.php)
- [`tests/Feature/Seo/SettingsFormSecretTest.php`](../../tests/Feature/Seo/SettingsFormSecretTest.php)
- [`tests/Unit/Core/AdminKit/AdminAssetRegistryMemoTest.php`](../../tests/Unit/Core/AdminKit/AdminAssetRegistryMemoTest.php)
- [`tests/Unit/Core/AdminKit/PublishAdminAssetsTest.php`](../../tests/Unit/Core/AdminKit/PublishAdminAssetsTest.php)

</details>

<!-- package-reference:end -->
