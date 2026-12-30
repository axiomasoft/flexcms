# K01: Онтология 5 сущностей и динамические границы слоёв

- **Версия:** 1.1 · **Владелец:** `flexcms/foundation` · **ADR:** [ADR-001](../../adr/ADR-001-five-entity-ontology-and-app-vs-site.md), [ADR-002](../../adr/ADR-002-unified-flexcms-namespace-and-corex-retirement.md), [ADR-005](../../adr/ADR-005-ring1-sdk-and-unified-module-manifest.md)
- **Фазы:** [P01](../../phases/P01.md), [P02](../../phases/P02.md), [P14](../../phases/P14.md) · **Маршруты:** [J01](../../journeys/J01-classic-shared-hosting-cms.md), [J02](../../journeys/J02-app-and-site-scope-isolation.md)

## 1. Динамическая проверка слоёв (`extra.flexcms.layer`)
Каждый `composer.json` внутри монорепо декларирует **`"extra": {"flexcms": {"layer": "foundation|platform|cms"}}`**. `PackageDependencyArchTest` строит карту `namespace → package → layer` из PSR-4 autoload (а не из ручного чёрного списка!) и проверяет уникальность всех PSR-4 префиксов.

| Слой | Может импортировать | Запрещено импортировать |
|---|---|---|
| `extra/vendors/*` (6 базовых) | PHP stdlib / внешние MIT | `FlexCMS\*`, `FlexStore\*`, `FlexCrm\*`, `App\*`, `Studio\*` |
| `core/sdk` (Ring-1) | PHP stdlib (`ext-json`) | `Illuminate\*`, `Laravel\*`, `Filament\*`, `FlexCrm\*` |
| `foundation` (`core/{sdk,kernel,foundation,schema,testing}`) | `extra/vendors/*`, `foundation` (DAG) | `platform`, `cms`, `FlexStore\*`, `FlexCrm\*`, `App\*`, `Studio\*` |
| `platform` (`core/*` остальные) | `extra/vendors/*`, `foundation`, `platform` (DAG) | `cms` (вкл. `packages/seo`, `packages/chat`), `FlexStore\*`, `FlexCrm\*`, `App\*` |
| `cms` (`packages/*`) | `extra/vendors/*`, `foundation`, `platform`, `cms` (DAG) | `FlexStore\*`, `Commerz\*`, `FlexCrm\*`, `App\*` |
| `Component` (`SsrBlock`, `AdminWidget`, `SpaPlacement`) | `flexcms/sdk`, контракты `OperationBus` | Прямые SQL-мутации, чужие `\Internal\*` |

## 2. Непереговорные инварианты
- 0 бизнес-литералов `flexcrm` в `core/*` (`NoBusinessLiteralsInCoreArchTest`).
- `packages/blocks` — 0 импортов из `Content`, `Publication`, `Render`, `Store`, `Chat`, `Crm`.
- `bootstrapper/src` и `core/trust/src/Verify` — 0 `Illuminate\*` и `Laravel\*`.
- Тесты `flexcms`: строго PHPUnit 12 (`"pestphp/pest-plugin": false`).
