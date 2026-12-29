# Сквозные маршруты приёмки `J01`–`J10`

> Все 10 маршрутов прогоняются на синтетических данных, PHP 8.5, Laravel 13, Filament 5, Livewire 4, PostgreSQL 17. Стенд сравнения: 4 vCPU, 8 ГБ RAM, SSD, независимый кластер `control` для `J10`. Ни один маршрут нельзя снять или подменить.

| ID | Маршрут | Контракты | Эталонный JSON | Ключевой порог успеха | Фаза |
|---|---|---|---|---|---|
| [J01](J01-stage1-install-and-editions.md) | Stage-1 установка и независимость `editions/*` | K01, K10 | [recovery-and-sitebundle.json](../golden-vectors/recovery-and-sitebundle.json) | 0 Laravel в `bootstrapper/`, 0 `Commerz` в `editions/cms`, 1 singleton `sys_installations` | P04, P12 |
| [J02](J02-authoring-blueprints-and-publish.md) | `Blueprints`, черновик, ревизия, релиз и маршруты | K07 | [document-and-release.json](../golden-vectors/document-and-release.json) | 0 runtime DDL, мультимножество `cms_references`, 1536B NFC, deferred redirect trigger | P06, P07 |
| [J03](J03-shared-sections-visual-editor-and-octane.md) | Общие секции, Visual Editor и изоляция Octane | K03, K07, K08 | [execution-context.json](../golden-vectors/execution-context.json) | 4/6→4/8→8/8, 0 `@island` у инспектора, 0 утечек за 500 запросов Octane | P07, P09 |
| [J04](J04-render-themes-studio-and-blocks.md) | 4-слойный каскад `Render`, `studio/` и блоки | K07 | [module-manifest.json](../golden-vectors/module-manifest.json) | 15/15 комбинаций каскада, 0 JS на статье, `catalogScans = 0` | P06, P12 |
| [J05](J05-media-dam-isolation-svg-and-revoke.md) | Media/DAM, изоляция отзывов, SVG и 5-этапный GC | K06 | [media-asset-and-tombstone.json](../golden-vectors/media-asset-and-tombstone.json) | Сайт B жив при отзыве A (`410`), 0% PHP-FPM для `/media/p/`, блокировка `CVE-2026-107380` | P05 |
| [J06](J06-azguard-admin-rbac-and-isolation.md) | `AzGuardPlugin::enforce(true)`, `Staff`/`Customer` и `Host` | K04, K08 | [execution-context.json](../golden-vectors/execution-context.json) | 7 пунктов в min CMS, `421` на чужой `Host`, `403` на `/livewire/update` после отзыва | P04, P09 |
| [J07](J07-operations-api-idempotency-and-mcp.md) | `core/operations`, OpenAPI, IETF draft-09 и MCP | K05 | [operation-and-mcp.json](../golden-vectors/operation-and-mcp.json) | `409`/`422` идемпотентность, `403 ai_action_forbidden`, двухидентификаторный аудит | P03 |
| [J08](J08-flexstore-checkout-races-and-outbox.md) | `FlexStore`: 20× гонки, `TwinPoint` и Outbox HMAC | K09 | [store-checkout-and-outbox.json](../golden-vectors/store-checkout-and-outbox.json) | 0 дублей заказа/резерва за 20 повторов, GET-first на попытке ≥ 2, 0 `FlexCMS\*` в `store/core` | P10 |
| [J09](J09-extensions-forms-and-chat.md) | Расширения (lease CAS), формы и чат | K02, K05 | [module-manifest.json](../golden-vectors/module-manifest.json) | 1 активная заявка, 0 авто-публикации при enable, `chat.write` отделён от `chat.read` | P08, P10 |
| [J10](J10-rollback-pitr-recovery-and-migrate.md) | `J8-A` (< 120 с), `J8-B` PITR (< 30 мин) и `SiteBundle` v2 | K10 | [recovery-and-sitebundle.json](../golden-vectors/recovery-and-sitebundle.json) | 0 потерянных заказов до WAL, 0 воскрешённых отзывов, 0 дублей при `SiteBundle` импорте | P11, P12 |
