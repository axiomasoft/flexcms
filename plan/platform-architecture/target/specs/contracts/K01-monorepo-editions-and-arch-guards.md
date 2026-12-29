# K01 · Монорепозиторий, редакции и архитектурные CI-гарды

- **Версия:** 2.0 · **Владелец:** Платформа (`composer.json`, `tests/Arch/*`, `editions/*`)
- **ADR:** [ADR-001](../../adr/ADR-001-monorepo-topology-and-corex-boundary.md), [ADR-012](../../adr/ADR-012-15-forbidden-cms-antipatterns-and-ci-guards.md)
- **Фазы:** [P01](../../phases/P01.md), [P12](../../phases/P12.md)
- **Маршруты:** [J01](../../journeys/J01-stage1-install-and-editions.md)

## 1. Инвариант границ слоёв

| Слой | Разрешённые импорты | Запрещённые импорты |
|---|---|---|
| `extra/vendors/*` (read-only) | Собственные зависимости | `CoreX\*`, `FlexCMS\*`, `FlexStore\*`, `FlexChat\*`, `App\*` |
| `bootstrapper/`, `packages/trust/src/Verify/` | Чистый PHP 8.5 + `ext-sodium` | `Illuminate\*`, `Laravel\*`, `CoreX\*`, `Packman\*`, любой `vendor/` |
| `core/*` (17 пакетов) | `extra/vendors/*`, разрешённый DAG `core/*` | `FlexCMS\*`, `FlexStore\*`, `FlexChat\*`, `App\*` |
| `packages/*` (12 пакетов) | `extra/vendors/*`, `core/*`, DAG `packages/*` | `FlexStore\*`, `FlexChat\*`, `Commerz\*`, `Chatom\*`, `App\*` |
| `products/store/core` | `extra/vendors/commerz/*`, `core/*` | `FlexCMS\*`, `FlexChat\*`, `App\*` |
| `products/store/cms-bridge` | `products/store/core`, `packages/*`, `core/*` | `FlexChat\*`, `App\*` |

## 2. Инвариант `extra/vendors/` (решение A1)

- `extra/manifest.json` содержит точный commit SHA и SHA-256 дерева для всех 7 вендоров (`packman`, `azguard`, `vaulter`, `tenant`, `commerz`, `chatom`, `themeply` — upstream-репозиторий `themeon`).
- Команда `composer vendor:verify` проверяет неизменность каждого файла в `extra/vendors/`.
- `packman/packages/plugins` присутствует в полном объёме (зависимость `azguard`, `vaulter`, `chatom`, `commerz`).

## 3. Независимость профилей сборки (`editions/*`)

| Профиль | Содержит `core/tenancy`? | Содержит `Commerz` / `Store`? | Содержит `Chatom` / `Chat`? | Содержит `examples/*`? |
|---|:---:|:---:|:---:|:---:|
| `editions/cms` | Нет | Нет | Нет | Нет |
| `editions/store` | Нет | Да (6 базовых пакетов `commerz`) | Нет | Нет |
| `editions/store-enterprise` | Нет | Да + 4 аддона | Опц. | Нет |
| `editions/agency` | Опц. (SaaS) | Опц. | Опц. | Нет |

## 4. Единый тестовый стек CI (решение A3)

- **PHPUnit 12** (`composer test:unit`, `test:arch`, `test:templates`, `test:filament`, `make test-pg`).
- **AST-тесты `tests/Arch/*` (`nikic/php-parser`):** `PackageDependencyArchTest`, `InternalEncapsulationArchTest`, `TableOwnershipArchTest`, `SiteAccessBoundaryTest`, `VendorReadOnlyArchTest`, `StageOneZeroDepArchTest`, `StoreCoreIsolationArchTest`, `AzGuardSurfaceTraitArchTest`, `NoAutoMigrationsArchTest`, `NoEnvOutsideConfigArchTest`.
- **PHPStan Level 8** (`phpstan-strict-rules` + `packman/devtools/config/phpstan-base.neon`), **`composer-dependency-analyser`**, **Pint**, **Rector**.
- На выходе [P12](../../phases/P12.md): **0 записей** в `APP_ALLOWLIST` и `READ_ONLY_ALLOWLIST` (кроме явно обоснованных read-only проверок bootstrap).
