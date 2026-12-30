# J08: Вынос `flexcms-bitrix-migrate` и `flexcms-search-meilisearch`, удаление WP

- **Контракты:** `K11` · **Эталон:** [platform-dist-manifest.json](../golden-vectors/platform-dist-manifest.json) · **Фазы:** `P09`, `P14`

## Пошаговый сценарий
1. Подтвердить наличие квитанций `docs/extraction-receipts/flexcms-bitrix-migrate.json` и `docs/extraction-receipts/flexcms-search-meilisearch.json` от `git filter-repo`.
2. Подтвердить, что `packages/bundle` содержит только `SiteBundle` v2 (`bnd_jobs`, `bnd_cursors`, `CatalogProductSink`).
3. Подтвердить, что `WordPressWxrImporter` полностью удалён (отдельного репозитория нет), а PG FTS `core/search` работает штатно без Meilisearch.

## Отрицательные контроли
| Проверка | Вход | Ожидаемое наблюдение | Дефект |
|---|---|---|---|
| Поиск `BitrixImporter` / `WordPressWxrImporter` / `CommerceMl1cImporter` | `! git grep -nE 'BitrixImporter\|WordPressWxrImporter\|CommerceMl1cImporter' -- packages core` | exit 0 (0 совпадений) | Не вынесен / не удалён |
| Битый SHA-256 секции `SiteBundle` | `SiteBundleImporter` | Отказ | Принят повреждённый бандл |

## Пороги приёмки
- `0` файлов `core/search-meilisearch/` и `packages/migrate/` в `flexcms`.
