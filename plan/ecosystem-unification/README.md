# Единая экосистема `FlexCMS + FlexCRM` (v3.1) · Трек унификации

Стратегический и инженерный план приведения **FlexCMS** и **FlexCRM** к единой модульной экосистеме — обновлён с учётом всех решений владельца и **6 прицельных технических ревью Claude Opus 5.5 (High)**.

- Упразднён независимый `corex`; `flexcms/*` — единое ядро экосистемы.
- Распределённое шасси `flexcrm/packages/{kernel,wire,outbox,runtime,testing}` и универсальный Ring-1 `flexcms/sdk` (`ModuleContract`) переносятся в `flexcms/core/*`.
- Зафиксированы 5 сущностей (**`App` / `Site` / `Module` / `Component` / `Package`**) и 3 глобальные топологии (**`classic` / `modular-box` / `distributed`**).
- В `flexcms/extra/vendors/` остаются **6 базовых вендоров** (`packman`, `azguard`, `tenant`, `vaulter`, `chatom` + npm `themeply`). Встроенными изолированными пакетами остаются `packages/chat`, `packages/seo`, `packages/forms`, `core/intl`.
- Выносятся ровно **3 отдельных репозитория**: **`flexstore`** (платный, + `commerz`), **`flexcms-bitrix-migrate`** (бесплатный), **`flexcms-search-meilisearch`** (бесплатный). WordPress-миграция удалена.

## Навигация

| Документ | Назначение |
|---|---|
| [target/README.md](target/README.md) | Индекс спецификационной системы `target/` (v3.1) |
| [target/AUDIT-REPORT.md](target/AUDIT-REPORT.md) | Фактический аудит обеих систем и сводка 6 ревью Opus 5.5 |
| [target/DECISION-REGISTER.md](target/DECISION-REGISTER.md) | 16 подтверждённых решений (`D01`–`D16`), закрытые `Q01`–`Q07` и 1 микро-вопрос (`M01`) |
| [target/TAXONOMY-AND-TOPOLOGY.md](target/TAXONOMY-AND-TOPOLOGY.md) | Онтология 5 сущностей (`ExecutionContext::$appId`, `site_sites.app_id`), 3 топологии, `BusInTransactionGuard` |
| [target/ADMIN-KIT-SPEC.md](target/ADMIN-KIT-SPEC.md) | `core/panels` + `core/admin-kit`, `FormSlotHandler`, XChaCha20 `CascadeSettingsStore`, `renderHook(HEAD_END)` + SRI |
| [target/DISTRIBUTED-CHASSIS-MAP.md](target/DISTRIBUTED-CHASSIS-MAP.md) | Перенос шасси, единый PG 17+ SQL `WireCommandStore`, `strictBackendAffinity`, усиленный `ClassicOutboxDriver` |
| [target/REPO-EXTRACTION-MAP.md](target/REPO-EXTRACTION-MAP.md) | Вынос 3 репо (`git filter-repo` + квитанции), 6 вендоров, `type: "artifact"` подписанный `platform-dist` |
| [target/REBUILD-ROADMAP.md](target/REBUILD-ROADMAP.md) | 5 волн, 14 фаз `P01`–`P14`, strangler-матрица |
| [target/ECOSYSTEM-EXECUTION-PROMPT.md](target/ECOSYSTEM-EXECUTION-PROMPT.md) | Инструкция запуска `P01`–`P14` через усиленный `eco_runner.py` |
| [target/AGENTS-MD-ADDENDUM.md](target/AGENTS-MD-ADDENDUM.md) | Готовые дополнения для `flexcms/AGENTS.md` и `flexcrm/AGENTS.md` |

## Связь с предыдущими планами

- Тактический запуск MVP (`W1`/`W2`): [../product-launch/01-MASTER-PLAN-TWO-WAVES.md](../product-launch/01-MASTER-PLAN-TWO-WAVES.md).
- Пересборка архитектуры FlexCMS v2 (`P01`–`P12`, выполнена): [../platform-architecture/target/README.md](../platform-architecture/target/README.md).
