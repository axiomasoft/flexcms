# ADR-010: Вынос ровно 3 репозиториев (`flexstore`, `flexcms-bitrix-migrate`, `flexcms-search-meilisearch`) и удаление WP

- **Статус:** Подтверждено владельцем (`D11`, `D12`, `D13`, `D15` в [DECISION-REGISTER.md](../DECISION-REGISTER.md))
- **Связанные контракты:** [K11](../specs/contracts/K11-platform-dist-and-repo-extraction.md)
- **Связанные спецификации:** [REPO-EXTRACTION-MAP.md](../REPO-EXTRACTION-MAP.md)
- **Связанные фазы:** [P07](../phases/P07.md), [P08](../phases/P08.md), [P09](../phases/P09.md)

## Контекст

Финальное решение владельца: не раздувать ядро редкими/платными модулями, но и не дробить на десятки репо базовые возможности, нужные большинству сайтов (чат/комменты/форум, SEO, формы, intl). WordPress-миграция не требуется вовсе. Аудит Opus #4 также указал на риск потери git-истории при копировании в gitignored `build/extracted/`.

## Решение

1. **Вынести ровно 3 отдельных репозитория** (через `git tag pre-extraction-p09` → `git filter-repo` → CI-проверка против `platform-dist` → коммит `docs/extraction-receipts/<repo>.json` → удаление в `flexcms`):
   - **`flexstore`** (платный): `products/store/*` + `CommerceMl1cImporter` (`flexstore/1c-exchange`) + `commerz` из upstream;
   - **`flexcms-bitrix-migrate`** (бесплатный): `BitrixImporter` + CLI/AdminKit UI;
   - **`flexcms-search-meilisearch`** (бесплатный): внешний драйвер поиска (PG FTS `core/search` остаётся в ядре).
2. **Удалить `WordPressWxrImporter`** в `P09` без создания отдельного репозитория.
3. **Оставить встроенными изолированными пакетами в `flexcms`:**
   - **`packages/chat`** (перенесён из `products/chat`, `flexcms/site` в `suggest`) + вендор **`chatom`** в `extra/vendors/` (итого **6 базовых вендоров**);
   - **`packages/seo`** (`flexcms/seo`, из коробки с привязкой к ревизиям, `P07`);
   - **`packages/forms`** и **`core/intl`**.

## Последствия

- **Плюсы:** максимально лёгкое ядро, 0 лишней прослойки `flexchat`, SEO и комменты/чат из коробки, полная сохранность git-истории вынесенных репо.
- **Цена:** 3 внешних репозитория, синхронизируемых через `platform-lock.json`.
