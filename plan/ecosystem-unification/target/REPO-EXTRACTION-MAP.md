# Карта выноса репозиториев и подписанная офлайн-дистрибуция

Решения владельца зафиксированы: **ядро остаётся лёгким**, базовый полезный функционал (чат/комменты/форум, SEO, формы, intl) остаётся встроенными изолированными пакетами, а **выносятся ровно 3 репозитория**. WordPress-миграция удалена (отдельного репо не будет).

## 1. Итоговая матрица продуктов и модулей

| Пакет / продукт | Решение | Куда идёт | Вендоры |
|---|---|---|---|
| **`flexstore`** (`products/store/*` + `CommerceMl1cImporter` как `flexstore/1c-exchange`) | **Вынести (платный)** | Отдельный репозиторий `axiomasoft/flexstore` | Забирает **`commerz`** (11 пакетов) из `flexcms/extra/vendors/` |
| **`flexcms-bitrix-migrate`** (`BitrixImporter` + CLI/AdminKit UI) | **Вынести (бесплатный)** | Отдельный репозиторий `axiomasoft/flexcms-bitrix-migrate` | — |
| **`flexcms-search-meilisearch`** (Meilisearch драйвер) | **Вынести (бесплатный)** | Отдельный репозиторий `axiomasoft/flexcms-search-meilisearch` | — (`core/search` с PG FTS остаётся в ядре!) |
| **`WordPressWxrImporter`** | **Удалить** | Удаляется в `P09` (без отдельного репо) | — |
| **`packages/chat`** (из `products/chat`, без жёсткого `flexcms/site`) | **Оставить в `flexcms`** | Встроенный изолированный модуль (комменты, чат, будущий форум) | **`chatom`** (7 пакетов) остаётся в `flexcms/extra/vendors/` |
| **`packages/seo`** (`flexcms/seo`) | **Оставить в `flexcms`** | Встроенный изолированный модуль из коробки (`P07`, с привязкой к ревизиям) | — |
| **`packages/forms`** и **`core/intl`** | **Оставить в `flexcms`** | Изолированные опциональные пакеты | — |

## 2. Базовые 6 вендоров в `flexcms/extra/vendors/`

- **Composer-вендоры (5):** `packman`, `azguard`, `tenant`, `vaulter`, `chatom` *(убирается только `commerz` → `flexstore`)*.
- **npm-вендоры (1):** `themeply` (`@themeply/css`).
- **Критическое правило (Opus #4 C1 — против split-brain в Composer):**
  - Удалить `rewrite.packages` и `rewrite.plugin_ids` в `scripts/sync-vendors.php`!
  - Обе системы (`flexcms` и `flexcrm`) и подписанный `platform-dist` используют **одни и те же канонические upstream-имена** (`M01` в [DECISION-REGISTER.md](DECISION-REGISTER.md): по умолчанию `axiomasoft/*`).
  - Развернуть проверку `EditionDistBuilder.php:172` так, чтобы она отвергала **не-канонические** переписанные имена.
  - Добавить cross-repo parity gate: один пакет = один SHA во всех репозиториях.

## 3. Безопасный workflow выноса без потери git-истории (Opus #4 C7)

Запрещено «экспортировать в gitignored `build/extracted/` и удалить в `flexcms`». В `P09` используется только обратимый процесс:
1. Поставить аннотированный тег `pre-extraction-p09` в `flexcms`.
2. В чистом временном клоне выполнить `git filter-repo` (сохраняя историю и blame) для `flexstore`, `flexcms-bitrix-migrate`, `flexcms-search-meilisearch`.
3. Проверить сборку каждого вынесенного репо против подписанного `platform-dist` (`flexstore` тянет `axiomasoft/commerz` из upstream).
4. Закоммитить квитанцию **`docs/extraction-receipts/<repo>.json`** (`url`, `head_sha`, `tag`, `verified_against_dist`) в `flexcms` (переживает `git clean -fdx`).
5. Только после этого коммитить удаление `products/store`, `packages/migrate`, `core/search-meilisearch` и `extra/vendors/commerz` в `flexcms`.

## 4. Точечная очистка жёстких связей

| Файл и строки | Нарушение | Фаза и фикс |
|---|---|---|
| `packages/setup/src/Schema/SetupSchemaCommand.php:166-169, 176-181` | Хардкод `packages/{setup,trust,system}`, `flexstore/store-core`, legacy `flexcms/delivery` | **`P03`** (рано!) + `P09`: `InstalledVersions::getInstallPath()` с `realpath` containment и fail-closed `null` |
| `core/foundation/src/Modules/Discovery/ModuleDiscoverer.php:295` | Хардкод префиксов `flexcms/ \| flexstore/ \| flexchat/` | `P09`: `config('flex-modules.official_prefixes', ['flexcms/'])` |
| `core/panels/src/Enums/AdminNavGroup.php` + `PanelContributionRegistry.php` | Закрытый enum и ветки `store`/`chat` | `P06`: открытый `NavigationRegistry` |
| `packages/chat/composer.json` + `ChatServiceProvider.php:27` | `flexcms/site` в `require` ради `class_exists(SiteCapabilities)` | `P09`: перевод в `suggest` + capability hook |
| `scripts/sync-vendors.php:25,63,210` | Хардкод 7 вендоров (`commerz`) и старый флаг `--themeon-dir` | `P09`: 6 базовых вендоров, `--themeply-dir`, убрать fallback на `tests/Fixtures/themeply` |

## 5. Подписанная офлайн-дистрибуция (`build-platform-dist.php` — Opus #4 C2–C6)

- **Единственный локальный канал:** Composer **`type: "artifact"`** (папка `.private-platform/flexcms/dist/` с `*.zip`). В корень `flexcrm/composer.json` прописывается `.private-platform/flexcms/dist`, в `apps/*/composer.json` — `../../.private-platform/flexcms/dist`.
- **`packages.json`:** только для HTTPS-реестра **`PubHub`** (с абсолютными HTTPS URL, **также** покрывается подписью!).
- **Герметичность и воспроизводимость:**
  - Сборка строго из **`git archive <source_commit>`** (отказ на dirty tree, без `vendor/`/`tests/`/мусора).
  - Явный allowlist из edition-манифестов, покрывающий **и `core/*`, и `packages/*`** (не только `core/*`!).
  - В каждый `.zip` записывается нормализованный `composer.json` с проставленным **`"version"`** и удалённым `"repositories"`.
  - Атомарная публикация через временный файл + `rename()`.
- **Двухэтапная подпись и lifecycle ключей:**
  1. `build` → unsigned артефакты (байт-в-байт сравниваются двумя прогонами).
  2. `sign` → Ed25519 подпись над `flexcms.platform-dist.v1\0` + RFC 8785 JCS дайджестом (`manifest.json` + `packages.json`).
  3. Публичный keyring коммитится в `flexcms/trust/keys.json` (`key_id`, `pubkey`, `not_before`, `not_after`, `revoked`) и закрепляется во `flexcrm/architecture/manifests/platform-trust.json`. Ключи `dev-*` отвергаются верификатором в prod.
