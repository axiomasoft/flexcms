# K11: Подписанный `type: "artifact"` `platform-dist` и вынос 3 репозиториев

- **Версия:** 1.1 · **Владелец:** `flexcms/trust`, `tools/release` · **ADR:** [ADR-010](../../adr/ADR-010-repository-extraction-flexstore-flexchat-importers.md), [ADR-011](../../adr/ADR-011-signed-platform-distribution-and-vendor-lock-parity.md)
- **Фазы:** [P08](../../phases/P08.md), [P09](../../phases/P09.md), [P10](../../phases/P10.md) · **Маршруты:** [J07](../../journeys/J07-flexstore-and-flexchat-extracted-install.md), [J08](../../journeys/J08-bitrix-and-meilisearch-extracted.md)

## 1. Подписанный `platform-dist`
- Герметичная сборка строго из `git archive <source_commit>` (отказ на dirty tree; удалён fallback на `tests/Fixtures/themeply`).
- Покрывает **и `core/*`, и `packages/*`** по allowlist из edition-манифестов.
- Единственный локальный канал — Composer **`type: "artifact"`** (в каждый `.zip` проставляется `"version"` и удаляется `"repositories"`). `packages.json` (абсолютные HTTPS URL) — только для `PubHub`, тоже подписывается!
- Пайплайн `build` (unsigned, байт-сравнение двух прогонов) → `sign` (`flexcms.platform-dist.v1\0` + RFC 8785 JCS); ключи в `flexcms/trust/keys.json` и `flexcrm/architecture/manifests/platform-trust.json`; `dev-*` ключи отклоняются в prod.
- Единые канонические Composer-имена 5 PHP-вендоров (без `rewrite.packages`!) + cross-repo parity gate.

## 2. Критерии выноса 3 репо в `P09`
- В `flexcms/extra/vendors/` ровно **6 вендоров**: 5 Composer (`packman`, `azguard`, `tenant`, `vaulter`, `chatom`) + 1 npm (`themeply`). `commerz` удалён.
- Вынесены через `git tag pre-extraction-p09` → `git filter-repo` → квитанции `docs/extraction-receipts/{flexstore,flexcms-bitrix-migrate,flexcms-search-meilisearch}.json`!
- **`WordPressWxrImporter` удалён**; `products/chat` перенесён в **`packages/chat`** (без жёсткого `flexcms/site`).
- `packages/bundle` содержит только `SiteBundle` v2 (`bnd_jobs`, `bnd_cursors`, `CatalogProductSink`).
