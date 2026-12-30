# Дорожная карта реализации (`P01`–`P14`, 5 волн, v3.1)

> **Инвариант:** после каждой фазы оба репозитория остаются на 100% зелёными. Одна фаза = один записываемый репозиторий (`flexcms` или `flexcrm`), один коммит (при `repair` допустим доп. коммит поверх), один `handoff.json`.

## 1. Граф зависимостей (DAG)

```mermaid
flowchart LR
  subgraph W1["Волна 1 · Фундамент ядра (flexcms)"]
    P01["P01: flexcms/* + foundation + dam + vendor names"]
    P02["P02: sdk(ModuleContract) + kernel + testing"]
    P03["P03: identity + tnt_user_profiles + trust/setup/system/ext"]
  end
  subgraph W2["Волна 2 · Шасси, Apps и Panels (flexcms)"]
    P04["P04: wire(PG17+) + dual outbox"]
    P05["P05: runtime + rt_apps + OperationBus"]
    P06["P06: core/panels (open registries + FormSlotHandler)"]
  end
  subgraph W3["Волна 3 · AdminKit, Dist и Вынос (flexcms)"]
    P07["P07: core/admin-kit + packages/seo"]
    P08["P08: platform-dist(artifact,build->sign) + bundle"]
    P09["P09: вынос flexstore/bitrix/meilisearch, удаление WP, chat встроен"]
  end
  subgraph W4["Волна 4 · Конвергенция (flexcrm)"]
    P10["P10: sync 6 vendors + platform-lock.json"]
    P11["P11: cutover 6 клеток + modules/crm/Sdk"]
    P12["P12: Settings/Bootstrap snapshot/Sites bridge"]
  end
  subgraph W5["Волна 5 · Коробка и Приёмка"]
    P13["P13: ModularBox (profiles.json + gate --profile=box)"]
    P14["P14: Cross-ecosystem J01-J10 + editions"]
  end

  P01 --> P02
  P02 --> P03
  P02 --> P04
  P03 --> P05
  P04 --> P05
  P03 --> P06
  P05 --> P06
  P06 --> P07
  P05 --> P08
  P07 --> P08
  P07 --> P09
  P08 --> P09
  P08 --> P10
  P09 --> P10
  P10 --> P11
  P11 --> P12
  P12 --> P13
  P09 --> P14
  P13 --> P14
```

## 2. Сводная таблица 14 фаз

| Фаза | Волна | Репо | Зависимости | Контракты | Маршруты | Главный результат |
|---|---|---|---|---|---|---|
| [P01](phases/P01.md) | W1 | `flexcms` | — | `K01`, `K02` | — | `core/core → core/foundation`, `core/media → core/dam`, `corex_* → scp_*/srch_*/xfer_*/intl_*`, `extra.flexcms.layer`, выравнивание имён вендоров (`M01`) |
| [P02](phases/P02.md) | W1 | `flexcms` | `P01` | `K01`, `K05` | — | `core/sdk` (`ModuleContract`), `core/kernel` (`strictBackendAffinity`), `core/testing` |
| [P03](phases/P03.md) | W1 | `flexcms` | `P02` | `K08` | `J02` | `core/identity` (`users`/`customers`/`sessions`), `tnt_user_profiles`, повышение `trust`/`setup`/`system`/`extensions`, ранняя чистка `SetupSchemaCommand` |
| [P04](phases/P04.md) | W2 | `flexcms` | `P02` | `K05`, `K06` | `J05`, `J06` | `core/wire` (единый PG 17+ SQL, `<app>_wire_commands`), `core/outbox` (lease/ordering/`sys_outbox_receipts`/`lease_epoch`) |
| [P05](phases/P05.md) | W2 | `flexcms` | `P03`, `P04` | `K03`, `K04`, `K07` | `J01`, `J02`, `J04` | `core/runtime`, `rt_apps`, `ExecutionContext::$appId`, `site_sites.app_id`, `OperationBus` + `BusInTransactionGuard`, XChaCha20 `CascadeSettingsStore` (`global`, `sys_settings_scope_ck`) |
| [P06](phases/P06.md) | W2 | `flexcms` | `P03`, `P05` | `K09` | `J02`, `J03` | Обобщение `core/panels` (`NavTarget::page`, эволюция `SlotContribution` + `FormSlotHandler`, фикс `PanelContributionRegistry`) |
| [P07](phases/P07.md) | W3 | `flexcms` | `P06` | `K10` | `J03` | `core/admin-kit` (`renderHook(HEAD_END)` + SRI + `bootstrap/cache/flex-admin-assets.php`, `MediaPickerField`), встроенный **`packages/seo`** |
| [P08](phases/P08.md) | W3 | `flexcms` | `P05`, `P07` | `K11` | `J01` | `build-platform-dist.php` (`git archive`, `type: "artifact"`, `build → sign`, `trust/keys.json`), `editions/platform-core`, `packages/bundle` |
| [P09](phases/P09.md) | W3 | `flexcms` | `P07`, `P08` | `K11` | `J07`, `J08` | `git filter-repo` + квитанции для **`flexstore`**, **`flexcms-bitrix-migrate`**, **`flexcms-search-meilisearch`**; удаление WP и `commerz`; перенос `products/chat → packages/chat` (6 базовых вендоров!) |
| [P10](phases/P10.md) | W4 | `flexcrm` | `P08`, `P09` | `K11`, `K12` | — | Синк 6 вендоров (вкл. `commerz`/`chatom` для облака), `platform-lock.json` + `platform-trust.json` + `sync-platform`, снятие `conflict corex` |
| [P11](phases/P11.md) | W4 | `flexcrm` | `P10` | `K02`, `K05`, `K06`, `K12` | `J04`, `J05`, `J06`, `J09` | Переход 6 клеток и 36 модулей на `flexcms/*`, удаление дублей `packages/*`, `modules/crm/Sdk`, 6 `tools/deptrac/modules-*.yaml`, полный `gate` |
| [P12](phases/P12.md) | W4 | `flexcrm` | `P11` | `K03`, `K09`, `K12` | `J09` | `Settings` (`global`), кросс-клеточный снапшот `ShellBootstrapController`, `PublicSitePublisherPort` + `bridge-sites-flexcms` |
| [P13](phases/P13.md) | W5 | `flexcrm` | `P12` | `K04`, `K12` | `J10` | Профиль `ModularBox` (`profiles.json`, `BoxControlPlane`, самоподписанный `tenant_binding`, `ENABLE+FORCE` RLS, `SET LOCAL ROLE`, `gate --profile=box`) |
| [P14](phases/P14.md) | W5 | `flexcms` | `P09`, `P13` | `K01`–`K12` | `J01`–`J10` | Итоговый сквозной прогон всех 3 топологий, zero-allowlist AST, `editions/` и финальный `platform-dist` |

## 3. Заметки по исполнению (после Opus #6)
- Внутри `P01` фазовый агент может выполнять механическую замену `CoreX\` → `FlexCMS\` детерминированным скриптом/Rector до ручной правки `core/foundation`/`core/dam` и AST-тестов.
- Перед стартом `P10` в `preflight` проверяется, что `packman@22c62dbb` опубликован в upstream (`git merge-base --is-ancestor`).
- Артефакты `build/platform-dist/` и `docs/extraction-receipts/*.json` сохраняются супервизором `eco_runner.py` в `$STATE/artifacts/<phase>/` до удаления worktree.
