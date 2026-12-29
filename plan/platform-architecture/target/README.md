# Целевая архитектура платформы `CoreX + FlexCMS + FlexStore` (v2)

> Инженерная спецификационная система (`target/` v2) с завершённым аудитом ([AUDIT-REPORT.md](AUDIT-REPORT.md)) и комплектом последовательного 12-агентного супервизора ([VNEXT-EXECUTION-PROMPT.md](VNEXT-EXECUTION-PROMPT.md)). Устраняет двойной вендоринг, фиксирует жёсткий read-only режим `extra/vendors/` (`A1`), clean-slate схему PG 17 (`A2`), единый стек **PHPUnit 12 + AST-тесты `tests/Arch/*` + PHPStan L8** (`A3`) внутри закреплённого образа `flexcms-t01:p1` (`PHP 8.5.13`) и нативную модель `tenant/postgres` для SaaS / `IsolationMode::Single` для коробки (`A4`).

Все документы проверены реальным аудитом кода `flexcms`, `corex`, `packman`, `azguard`, `vaulter`, `tenant`, `commerz` и `chatom`. **Свобода для домысливания исполнителей устранена:** каждая таблица, класс, метод, контракт, upstream-требование, приёмочный маршрут, `writeSet`, `readMap` и фаза описаны до точных контрактов и проверяются автоматическим валидатором.

```bash
python3 plan/platform-architecture/target/check_target_plan.py
python3 plan/supervisor-kit/vnext.py check
```

## 1. Навигация по документам

### Ядро архитектуры, аудит и запуск (9 файлов)
| Документ | Содержание |
|---|---|
| [AUDIT-REPORT.md](AUDIT-REPORT.md) | Результаты предзапускного аудита (12 находок исправлено), baseline `368564b`, каноническая Docker-среда `flexcms-t01:p1` |
| [VNEXT-EXECUTION-PROMPT.md](VNEXT-EXECUTION-PROMPT.md) | Запуск 12 фаз через супервизор (`vnext_runner.py` / интерактивный диспетчер), схема `handoff.json`, протокол восстановления |
| [GLOSSARY.md](GLOSSARY.md) | Канонический словарь, запрещённые синонимы, единый реестр префиксов таблиц, RFC 9457 |
| [TARGET-PACKAGE-MAP.md](TARGET-PACKAGE-MAP.md) | Полная карта 7 вендоров, 17 `core/`, `bootstrapper/`, 12 `packages/`, `products/`, `editions/`, `studio/`, `examples/` |
| [MODULE-SDK-SPEC.md](MODULE-SDK-SPEC.md) | Единый compile-time Module SDK поверх реального `Packman`, `flex:modules:compile`, PG 17 блокировки |
| [COREX-INTEGRATION-MAP.md](COREX-INTEGRATION-MAP.md) | Интеграция всех 17 пакетов `core/` (включая `operations`, `tools`, `workflow`, `scheduler`, `search-meilisearch`) и сжатие `core/access` |
| [ADMIN-UX-MAP.md](ADMIN-UX-MAP.md) | Адаптивный Filament 5 `/admin`, совместная работа `PackmanFilamentPlugin` + `AzGuardPlugin::enforce(true)`, 5 экранов |
| [REBUILD-ROADMAP.md](REBUILD-ROADMAP.md) | 4 волны, 12 фаз `P01`–`P12`, Mermaid DAG, линейный порядок `executionOrder`, матрица нулевого разлома билда |
| [../../supervisor-kit/README.md](../../supervisor-kit/README.md) | Руководство по `vnext.py`, `vnext_agents.py`, `vnext_runner.py`, `vnext-run-qa.sh` |

### Архитектурные решения (12 ADR)
- [ADR-001](adr/ADR-001-monorepo-topology-and-corex-boundary.md) — Монорепозиторий и граница `CoreX`
- [ADR-002](adr/ADR-002-ubiquitous-language-package-anatomy-and-rfc9457.md) — Единый словарь, анатомия пакета и RFC 9457
- [ADR-003](adr/ADR-003-unified-module-sdk-and-packman-consolidation.md) — Compile-time Module SDK и `core/schema`
- [ADR-004](adr/ADR-004-corex-operations-unified-api-and-mcp-security.md) — `core/operations`, OpenAPI и безопасность MCP `core/tools`
- [ADR-005](adr/ADR-005-content-model-blueprints-and-three-layer-storage.md) — `Blueprints` и 3-слойное хранилище PG 17
- [ADR-006](adr/ADR-006-blocks-themes-studio-layer-and-visual-editor.md) — `packages/blocks`, `studio/` и Visual Editor
- [ADR-007](adr/ADR-007-unified-media-dam-over-vaulter.md) — Media/DAM поверх `Vaulter` и `core/media`
- [ADR-008](adr/ADR-008-unified-identity-access-azguard-and-tenancy.md) — Идентичность, `AzGuard` и `tenant/postgres`
- [ADR-009](adr/ADR-009-adaptive-filament5-admin-panel-and-ux-contract.md) — Адаптивная админка Filament 5
- [ADR-010](adr/ADR-010-commerce-boundary-flexstore-and-commerz.md) — Граница торговли `FlexStore` и `Commerz`
- [ADR-011](adr/ADR-011-delivery-decomposition-vendoring-and-lifecycle.md) — Распил `delivery`/`installer`/`profiles` и PITR
- [ADR-012](adr/ADR-012-15-forbidden-cms-antipatterns-and-ci-guards.md) — 15 запрещённых антипаттернов и CI-гарды

### Реестр данных и upstream-требований (6 файлов)
- [specs/ownership.md](specs/ownership.md) — единственный писатель на каждую физическую таблицу, все `SchemaSet`, 5-уровневый порядок блокировок
- [specs/upstream-requests/README.md](specs/upstream-requests/README.md), [UR-01](specs/upstream-requests/UR-01-packman.md), [UR-02](specs/upstream-requests/UR-02-azguard.md), [UR-03](specs/upstream-requests/UR-03-vaulter.md), [UR-04](specs/upstream-requests/UR-04-commerz.md)

### DDL-спецификации PG 17 (6 файлов)
- [specs/ddl/README.md](specs/ddl/README.md)
- [01-core-access-tenant-control.md](specs/ddl/01-core-access-tenant-control.md)
- [02-site-trust-setup-system.md](specs/ddl/02-site-trust-setup-system.md)
- [03-media-dam.md](specs/ddl/03-media-dam.md)
- [04-content-blueprints-publication.md](specs/ddl/04-content-blueprints-publication.md)
- [05-store-extensions-forms-chat.md](specs/ddl/05-store-extensions-forms-chat.md)

### Карты классов, сигнатур и маппинга кода (7 файлов)
- [01-sdk-and-schema-engine.md](specs/classes/01-sdk-and-schema-engine.md)
- [02-core-context-access-ops-tools.md](specs/classes/02-core-context-access-ops-tools.md)
- [03-site-trust-setup-system.md](specs/classes/03-site-trust-setup-system.md)
- [04-media-dam.md](specs/classes/04-media-dam.md)
- [05-content-blueprints-pub-render.md](specs/classes/05-content-blueprints-pub-render.md)
- [06-admin-filament-azguard.md](specs/classes/06-admin-filament-azguard.md)
- [07-store-extensions-forms-chat-migrate.md](specs/classes/07-store-extensions-forms-chat-migrate.md)

### Формальные контракты K01–K10 (10 файлов)
- [K01](specs/contracts/K01-monorepo-editions-and-arch-guards.md) · [K02](specs/contracts/K02-module-sdk-compilation-and-locks.md) · [K03](specs/contracts/K03-execution-context-tenancy-and-octane.md) · [K04](specs/contracts/K04-identity-azguard-and-host-security.md) · [K05](specs/contracts/K05-operations-idempotency-and-mcp.md) · [K06](specs/contracts/K06-media-dam-delivery-and-svg-security.md) · [K07](specs/contracts/K07-content-blueprints-publication-and-render.md) · [K08](specs/contracts/K08-admin-filament5-ux-and-safety.md) · [K09](specs/contracts/K09-flexstore-checkout-and-signed-outbox.md) · [K10](specs/contracts/K10-stage1-trust-recovery-and-migrate.md)

### Сквозные маршруты приёмки и эталонные JSON (19 файлов)
- [journeys/README.md](journeys/README.md) · [J01](journeys/J01-stage1-install-and-editions.md) · [J02](journeys/J02-authoring-blueprints-and-publish.md) · [J03](journeys/J03-shared-sections-visual-editor-and-octane.md) · [J04](journeys/J04-render-themes-studio-and-blocks.md) · [J05](journeys/J05-media-dam-isolation-svg-and-revoke.md) · [J06](journeys/J06-azguard-admin-rbac-and-isolation.md) · [J07](journeys/J07-operations-api-idempotency-and-mcp.md) · [J08](journeys/J08-flexstore-checkout-races-and-outbox.md) · [J09](journeys/J09-extensions-forms-and-chat.md) · [J10](journeys/J10-rollback-pitr-recovery-and-migrate.md)
- [golden-vectors/README.md](golden-vectors/README.md) (7 эталонных `.json`-векторов)

### Фазы реализации P01–P12, брифы и автоматизация (27 файлов)
- [P01](phases/P01.md) · [P02](phases/P02.md) · [P03](phases/P03.md) · [P04](phases/P04.md) · [P05](phases/P05.md) · [P06](phases/P06.md) · [P07](phases/P07.md) · [P08](phases/P08.md) · [P09](phases/P09.md) · [P10](phases/P10.md) · [P11](phases/P11.md) · [P12](phases/P12.md)
- `briefs/P01.md`–`briefs/P12.md` — автогенерируемые компактные пакеты для 12 изолированных агентов (`vnext.py render`).
- [seams.v2.json](seams.v2.json) — машиночитаемый граф стыков, `executionOrder`, `writeSet`, контрактов, маршрутов и владельцев таблиц.
- [operations.vnext.json](operations.vnext.json) — машиночитаемое расписание 12 агентов (`readMap`, `writeSet`, критерии `S P N X B I`, приёмочные команды, `extraHandoffChecks`).
- [check_target_plan.py](check_target_plan.py) — статический валидатор всей директории.
