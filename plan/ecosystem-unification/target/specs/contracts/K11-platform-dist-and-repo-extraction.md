# K11: Подписанный `type: "artifact"` `platform-dist` и вынос 3 репозиториев

- **Версия:** 1.2 · **Владелец:** `flexcms/trust`, `tools/release` · **ADR:** [ADR-010](../../adr/ADR-010-repository-extraction-flexstore-flexchat-importers.md), [ADR-011](../../adr/ADR-011-signed-platform-distribution-and-vendor-lock-parity.md)
- **Фазы:** [P08](../../phases/P08.md), [P09](../../phases/P09.md), [P10](../../phases/P10.md) · **Маршруты:** [J07](../../journeys/J07-flexstore-and-flexchat-extracted-install.md), [J08](../../journeys/J08-bitrix-and-meilisearch-extracted.md)

## 1. Подписанный `platform-dist`
- Герметичная сборка строго из `git archive <source_commit>` (отказ на dirty tree; удалён fallback на `tests/Fixtures/themeply`).
- Покрывает **и `core/*`, и `packages/*`** по license allowlist из edition-манифестов (`core/*` = `MIT`, `packages/*` = `proprietary` в приватном dist; неизвестная лицензия отклоняется).
- Внешний канал для `flexcrm` — Composer **`type: "artifact"`** (в каждый `.zip` проставляется монотонный SemVer `dist_version` из `platform-lock.json` и удаляется `"repositories"`; `sync-platform` чистит `.private-platform/flexcms/dist` перед копированием). Внутренний канал `editions/*` явно использует `file:///dist` для локальных офлайн-сборок редакций. `packages.json` (абсолютные HTTPS URL) — только для `PubHub`, тоже подписывается!
- Пайплайн `build` (unsigned, байт-сравнение двух прогонов) → `sign` (`flexcms.platform-dist.v1\0` + RFC 8785 JCS); **3 профиля доверия** в `flexcms/trust/keys.json` и `flexcrm/architecture/manifests/platform-trust.json`: **`dev`**, **`pipeline`** (ключ инжектируется супервизором через `$ECO_SIGNING_KEY` в `P08`/`P09`), **`prod`** (`--profile=prod` отвергает и `dev-*`, и `pipeline-*` ключи!).
- Единый путь передачи артефакта в `P10`: **`$ECO_ARTIFACTS_DIR/P09/build/platform-dist`**.
- Единые канонические Composer-имена 5 PHP-вендоров (без `rewrite.packages` и hardcoded regex в `scripts/sync-vendors.php:381-384`!) + cross-repo parity gate (`chatom` переводится с `knowkit` на `axiomasoft/chatom@1c2b8683`, `packman` поднимается `0.1.2 → 0.1.4`).

## 2. Критерии выноса 3 репо в `P09`
- В `flexcms/extra/vendors/` ровно **6 вендоров**: 5 Composer (`packman`, `azguard`, `tenant`, `vaulter`, `chatom`) + 1 npm (`themeply`). `commerz` удалён.
- Вынесены через `git tag pre-extraction-p09` → `git filter-repo` → квитанции `docs/extraction-receipts/{flexstore,flexcms-bitrix-migrate,flexcms-search-meilisearch}.json`!
- **`WordPressWxrImporter` удалён**; `products/chat` перенесён в **`packages/chat`** и переименован **`flexchat/chat` (`FlexChat\`) → `flexcms/chat` (`FlexCMS\Chat\`)** с условным `prerequisiteSets` (только при `InstalledVersions::isInstalled('flexcms/site')`).
- В `editions/` удаляются `store` и `store-enterprise` (переезжают в `flexstore`), а `flexcms/migrate` заменяется на `flexcms/bundle` в `cms` и `agency`.
- В `P09` также завершается перенос ~20 потребителей `core/foundation/src/Messaging/*` (`sys_outbox_messages`/`sys_inbox_messages`) на `EventPublisherInterface`.
- `packages/bundle` содержит только `SiteBundle` v2 (`bnd_jobs`, `bnd_cursors`, `CatalogProductSink`).
