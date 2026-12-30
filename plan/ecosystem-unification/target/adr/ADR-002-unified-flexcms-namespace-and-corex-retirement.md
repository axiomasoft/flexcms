# ADR-002: Единый бренд `flexcms/*`, `core/foundation`, `core/dam` и динамический AST-гард

- **Статус:** Принято (`Q03=A`, `D03` в [DECISION-REGISTER.md](../DECISION-REGISTER.md))
- **Связанные контракты:** [K01](../specs/contracts/K01-five-entity-ontology-and-layer-boundaries.md), [K02](../specs/contracts/K02-unified-namespace-and-corex-retirement.md)
- **Связанные спецификации:** [TARGET-PACKAGE-MAP.md](../TARGET-PACKAGE-MAP.md)
- **Связанные фазы:** [P01](../phases/P01.md), [P11](../phases/P11.md)

## Контекст

`axiomasoft/corex` упразднён. При переходе на `flexcms/*` возникли две проблемы: коллизия `core/media` vs `packages/media`, и двусмысленное имя `core/core` (`flexcms/core`). Кроме того, аудит Opus #1 указал, что ручной чёрный список запрещённых namespace в AST-тесте пропускает новые CMS-пакеты (например `FlexCMS\Seo`), а таблицы `corex_*` не имеют установленной прод-базы и должны быть переименованы сразу.

## Решение

1. Перевести все платформенные и CMS-пакеты на единый бренд **`flexcms/*`** / **`FlexCMS\*`**.
2. Переименовать `core/media` → **`core/dam`** (`flexcms/dam`, `FlexCMS\Dam\`) и `core/core` → **`core/foundation`** (`flexcms/foundation`, `FlexCMS\Foundation\`).
3. Переименовать таблицы с устаревшим префиксом `corex_*` в **`scp_*`**, **`srch_*`**, **`xfer_*`**, **`intl_*`** в `P01`.
4. **Динамический AST-гард вместо ручных списков:** каждый `composer.json` монорепо декларирует `"extra": {"flexcms": {"layer": "foundation|platform|cms"}}`. `PackageDependencyArchTest` строит карту `namespace → package → layer` прямо из PSR-4 autoload и запрещает импорты вверх (`foundation → platform|cms`, `platform → cms`).
5. Добавить **тест уникальности PSR-4 префиксов**, исключающий повторную коллизию типа `media`/`dam`.

## Последствия

- **Плюсы:** один бренд, чистые имена таблиц, новый CMS-пакет вроде `packages/seo` автоматически защищён AST-гардом.
- **Цена:** единовременный механический Rector/AST-рефакторинг в `P01` (`flexcms`) и `P11` (`flexcrm`).
