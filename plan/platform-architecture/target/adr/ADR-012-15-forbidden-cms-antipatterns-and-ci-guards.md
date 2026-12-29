# ADR-012: 15 запрещённых антипаттернов CMS и автоматические CI-гарды

- **Статус:** Принято (v2)
- **Связанные контракты:** [K01](../specs/contracts/K01-monorepo-editions-and-arch-guards.md)
- **Связанные фазы:** [P01](../phases/P01.md)–[P12](../phases/P12.md)

## Контекст

Каждая архитектурная ошибка, допущенная однажды в монолитной CMS, имеет свойство возвращаться в новых модулях. Поэтому все 15 критических антипаттернов переводятся из словесных рекомендаций в жёсткие автоматические проверки на базе **PHPUnit 12 + AST-тестов `tests/Arch/*` (`nikic/php-parser`) + PHPStan Level 8 (`phpstan-strict-rules` + `packman/devtools`) + `composer-dependency-analyser`** (решение A3).

## Решение

Ниже — полный перечень 15 запрещённых антипаттернов и конкретный автоматический CI-гард для каждого:

| # | Запрещённый антипаттерн | Автоматический CI-гард (PHPUnit 12 / PHPStan / Script) |
|---|---|---|
| 1 | Локальные правки внутри `extra/vendors/` | `VendorReadOnlyArchTest` + `composer vendor:verify` (SHA-256 по `extra/manifest.json`) |
| 2 | Циклы и восходящие импорты (`App\*` в пакетах, `FlexStore\*` в `packages/*`, `FlexCMS\*` в `core/*` и `products/store/core`) | `PackageDependencyArchTest` (расширение `tests/Arch/PackageDependencyArchTest.php`) + `StoreCoreIsolationArchTest` |
| 3 | Межпакетные импорты `\Internal\` и прямые SQL к чужим таблицам | `InternalEncapsulationArchTest` + `TableOwnershipArchTest` (0 allowlist после [P09](../phases/P09.md)) |
| 4 | Фреймворк/vendor-зависимости в Stage-1 и `trust/src/Verify/` (`ARCH-12`) | `StageOneZeroDepArchTest` (расширение `PackageDependencyArchTest::test_installer_and_delivery_trust_have_zero_framework_imports`) |
| 5 | Runtime `loadMigrationsFrom()` или DDL из веб-запроса `/admin` | `NoAutoMigrationsArchTest` (запрет `loadMigrationsFrom` и `Schema::create/table/drop` вне `database/migrations/` и `core/schema`) |
| 6 | Замыкания (`Closure`) в скомпилированном реестре модулей или обращение к БД на `flex:modules:compile` | `ModuleCompilationOfflineTest` (прогон без БД + проверка `var_export`/0 `Closure`) |
| 7 | Обход `AzGuard` (`overrideAccess`, `isAdminBypass`, `enforce(false)`, `MatrixPanel`, `Packman\...\Authorizes*` без обёртки `AzGuard`) | `AzGuardSurfaceTraitArchTest` + `SiteAccessBoundaryTest` + grep-гард на `enforce(false)`/`isAdminBypass`/`overrideAccess` |
| 8 | Использование `env()` вне `config/*.php` (включая `TrustProxies` в `withMiddleware()`) | `NoEnvOutsideConfigArchTest` (AST-поиск вызовов `env()` в `app/`, `core/`, `packages/`, `products/`) |
| 9 | Fallback неизвестного `Host` к Primary Site (Host-Header Injection) | `HostHeaderInjectionTest` (ожидается `421`, никогда не `200`) |
| 10 | Мутируемые `static`-свойства / утечка `ExecutionContext` между запросами Octane и джобами | PHPStan-правило в `packman/devtools` / `OctaneContextIsolationArchTest` + `OctaneContextLeakTest` |
| 11 | `ffi.enable=true` в `php-fpm` или использование ImageMagick для SVG | `MediaSecurityConfigTest` + `MediaSecurityUploadTest` (`<!DOCTYPE`/`<!ENTITY`, `CVE-2026-107380`, pixel-bomb) |
| 12 | Оборачивание инспектора блоков/модалок в Livewire 4 `@island` или проверка `lock_version` после `beforeSave()` | `VisualEditorBladeGuardTest` (запрет `@island` в `resources/views/` и шаблонах инспектора) + `OptimisticLockBeforeSaveTest` |
| 13 | HTTP-вызовы проверки лицензии на клиентских запросах или runtime kill-switch | `OfflineLicenseVerificationTest` (фейковый HTTP-клиент падает на любом исходящем запросе во время HTTP-цикла) |
| 14 | Автоматический `POST` при повторе outbox-события на попытке ≥ 2 или смешивание `sendSecret`/`replySecret` | `OutboxSignedExchangeTest` (проверка строгого `GET`-first и несовпадения секретов) |
| 15 | Исполнение мутаций `publish`/`delete`/`manage_roles` от `PrincipalKind::AiAgent` или смешивание `SchemaScope` в `migrateSets()` | `McpAiSecurityTest` (`403 ai_action_forbidden`) + `SchemaGroupExecutorTest` (`Dedicated` → `Central` → `Tenant`) |

## Команды единого CI-пайплайна

```bash
composer vendor:verify
make qa          # pint, rector --dry-run, phpstan L8, composer-dependency-analyser, blade-check, theme-check, ci-pins, unit, arch, templates
make test-pg     # PG 17: filament, core, cms, media, store, chat, migrate, acceptance, performance
```

## Последствия

- **Плюсы:** все 15 критических рисков блокируются автоматически до merge, нулевая зависимость от дисциплины памяти разработчика, единый быстрый стек без дублирующих инструментов.
- **Цена:** строгая нулевая толерантность к allowlist-исключениям в `tests/Arch/*` на финальной фазе [P12](../phases/P12.md).
