# Карта классов 07: `packages/bundle`, `build-platform-dist.php` и вынос 3 репо

> См. [ADR-010](../../adr/ADR-010-repository-extraction-flexstore-flexchat-importers.md), [ADR-011](../../adr/ADR-011-signed-platform-distribution-and-vendor-lock-parity.md), [REPO-EXTRACTION-MAP.md](../../REPO-EXTRACTION-MAP.md), [K11](../contracts/K11-platform-dist-and-repo-extraction.md), [P08](../../phases/P08.md), [P09](../../phases/P09.md).

## 1. Вынос 3 репозиториев (через `git filter-repo` + квитанции) и удаление WP

| Источник | Целевой репозиторий / действие | Фаза |
|---|---|---|
| `products/store/*` + `CommerceMl1cImporter.php` + `commerz` | **`axiomasoft/flexstore`** (`docs/extraction-receipts/flexstore.json`) | `P09` |
| `packages/migrate/src/Importers/BitrixImporter.php` | **`axiomasoft/flexcms-bitrix-migrate`** (`docs/extraction-receipts/flexcms-bitrix-migrate.json`) | `P09` |
| `core/search-meilisearch/` | **`axiomasoft/flexcms-search-meilisearch`** (`docs/extraction-receipts/flexcms-search-meilisearch.json`) | `P09` |
| `packages/migrate/src/Importers/WordPressWxrImporter.php` | **Удалён** (без отдельного репозитория) | `P09` |
| `products/chat/` | Перенесён в **`packages/chat/`** (встроен в `flexcms`, `flexcms/site` в `suggest`, `chatom` остаётся!) | `P09` |
| `SiteBundle` v2 + `CatalogProductSink` | **`packages/bundle/`** (`bnd_jobs`, `bnd_cursors`) | `P08` |

## 2. Инструменты дистрибуции
- `tools/release/build-platform-dist.php` — `git archive <source_commit>`, `core/*` + `packages/*` allowlist, stamped `"version"`, stripped `"repositories"`, `build` (unsigned) → `sign` (`flexcms.platform-dist.v1\0`), атомарная запись (tmp + rename), `type: "artifact"` + подписанный `packages.json` для `PubHub`.
- `trust/keys.json` (`flexcms`) + `architecture/manifests/platform-trust.json` (`flexcrm`).
- `scripts/sync-vendors.php` — без `rewrite.packages`/`rewrite.plugin_ids`, 6 базовых вендоров (5 Composer + 1 npm `themeply`), `--themeply-dir`, без fallback на `tests/Fixtures/themeply`.
- `editions/platform-core` — 12 обязательных `core/*` пакетов.
