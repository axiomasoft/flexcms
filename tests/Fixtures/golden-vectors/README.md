# Эталонные JSON-векторы (`golden-vectors/`)

> Все файлы валидируются [check_target_plan.py](../check_target_plan.py) и используются напрямую в контрактных PHPUnit 12 тестах фаз `P02`–`P12`.

| Файл | Контракт | Маршруты | Назначение |
|---|---|---|---|
| [execution-context.json](execution-context.json) | K03, K04 | J03, J06 | Конверт `ExecutionContext`, `ScopeDimension`, ключи кэша, `SiteBinding` |
| [module-manifest.json](module-manifest.json) | K02, K07 | J04, J09 | Скомпилированная запись `flex-modules.php` (0 `Closure`), `override.json` |
| [document-and-release.json](document-and-release.json) | K07 | J02, J03 | `cms_documents`/`variants`/`drafts`/`revisions`/`references` и `pub_releases` манифест |
| [media-asset-and-tombstone.json](media-asset-and-tombstone.json) | K06 | J05 | `med_files`, `med_tombstones`, SEO-URL с `focal_x/y`, пресет |
| [operation-and-mcp.json](operation-and-mcp.json) | K05 | J07 | `OperationContext`, RFC 9457, IETF draft-09, MCP `tools/call` и `sys_audit_log` |
| [store-checkout-and-outbox.json](store-checkout-and-outbox.json) | K09 | J08 | `terms.v1`, `execution_refs`, `sales.order_placed` v1 (7 полей), 9-строчный HMAC |
| [recovery-and-sitebundle.json](recovery-and-sitebundle.json) | K10 | J01, J10 | Ed25519 конверт, `topology.json`, `sys_restrictions` (`intent`+`confirmed`), `SiteBundle` v2 |
