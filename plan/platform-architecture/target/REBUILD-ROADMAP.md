# Дорожная карта пересборки (REBUILD-ROADMAP v2)

> **4 волны · 12 самодостаточных фаз (`P01`–`P12`) · 12 изолированных агентов строго последовательно.** Жёсткое правило: **на выходе КАЖДОЙ фазы сборка компилируется и проходит `plan/supervisor-kit/vnext-run-qa.sh qa && plan/supervisor-kit/vnext-run-qa.sh pg && plan/supervisor-kit/vnext-run-qa.sh vendor-verify` с `exit 0`.** Запрещено удалять старый контракт раньше, чем все его потребители переведены (strangler-матрица в разделе 3).
>
> **Запуск и аудит:** [AUDIT-REPORT.md](AUDIT-REPORT.md) · [VNEXT-EXECUTION-PROMPT.md](VNEXT-EXECUTION-PROMPT.md) · [operations.vnext.json](operations.vnext.json) · [Супервизор](../../supervisor-kit/README.md).

## 1. Граф зависимостей фаз (DAG)

```mermaid
flowchart LR
  P01["P01: Монорепо + CoreX + PHPUnit 12"] --> P02["P02: Module SDK + core/schema"]
  P02 --> P03["P03: ExecutionContext + core/access + ops + tools"]
  P03 --> P04["P04: site + trust + setup + system + bootstrapper"]
  P03 --> P05["P05: Media/DAM (core/media + packages/media)"]
  P04 --> P06["P06: content + Blueprints + blocks + render"]
  P05 --> P06
  P06 --> P07["P07: publication (Draft→Revision→Release)"]
  P04 --> P08["P08: extensions + forms"]
  P07 --> P08
  P07 --> P09["P09: Filament 5 + AzGuardPlugin + снятие Bridge"]
  P08 --> P09
  P09 --> P10["P10: products/store/* + products/chat"]
  P07 --> P11["P11: packages/migrate + SiteBundle v2"]
  P10 --> P11
  P09 --> P12["P12: editions + J01-J10 + финальная приёмка"]
  P11 --> P12
```

## 2. Линейный порядок 12-агентного исполнения (`executionOrder`)

Архитектурный DAG выше допускает `P04 || P05`, однако обе фазы меняют общие файлы `composer.json`, `composer.lock`, `phpunit.xml`, `phpstan.neon`, `rector.php`, `pint.json`, `composer-dependency-analyser.php` и `app/Providers/PublicationBindings.php`. Поэтому супервизор (`vnext.py` / `vnext_runner.py`, `serial: true`) запускает **ровно одного агента в каждый момент времени** строго в каноническом порядке:

`P01 → P02 → P03 → P04 → P05 → P06 → P07 → P08 → P09 → P10 → P11 → P12`

Каждый агент работает в своём `git worktree` от `vnext/architecture-v2`, проходит проверки в `flexcms-t01:p1` (`PHP 8.5.13`) + PG 17, делает 1 чистый коммит (`feat(vnext/Pxx): ...`), формирует `handoff.json`, проходит автоматический `vnext.py gate --run-acceptance`, после чего супервизор выполняет `git merge --ff-only` и переходит к следующей фазе.

## 3. Сводная таблица фаз

| Фаза | Волна | Зависимости | Контракты | Маршруты | Upstream | Главный выход |
|---|---|---|---|---|---|---|
| [P01](phases/P01.md) | 1. Фундамент | — | K01 | — | — | Плоский `extra/vendors/`, 16 перенесённых `core/*` (вкл. `operations`, `tools`, `workflow`, `scheduler`, `search*`), перевод тестов на PHPUnit 12, `VendorReadOnlyArchTest` |
| [P02](phases/P02.md) | 1. Фундамент | P01 | K02 | — | [UR-01](specs/upstream-requests/UR-01-packman.md) | `CoreX\Modules\*`, оффлайн `flex:modules:compile` (0 `Closure`), `sys_lifecycle_locks`, новый `core/schema` (`SchemaGroupExecutor`), `packman/plugins` сохранён |
| [P03](phases/P03.md) | 1. Фундамент | P02 | K03, K04, K05 | J07 | [UR-02](specs/upstream-requests/UR-02-azguard.md) | `ExecutionContext` над `Tenant\Tenant`, сжатый `core/access` (56→~18 ф.), `core/operations` (`OperationContext`, IETF draft-09), `core/tools` (MCP `2025-11-25` + бан `AiAgent`), обновлённые `custom-fields`/`intl`/`search`/`notifications`/`webhooks`/`import-export`/`workflow` |
| [P04](phases/P04.md) | 2. Платформа | P03 | K04, K10 | J01 | — | `bootstrapper/`, `packages/{trust,setup,system,site}`, `StaffUser`/`Customer`, `site_bindings`, `TrustProxies`/`TrustHosts`, `editions/`/`config/platform/`; временные `@internal` compat-фасады для `FlexCMS\Sites\*` (снимаются в `P09`) |
| [P05](phases/P05.md) | 2. Платформа | P03 | K06 | J05 | [UR-03](specs/upstream-requests/UR-03-vaulter.md) | `core/media` DAM-ядро (`med_tombstones`, SVG, `Vips`/`Gd`/`Imgproxy`, 5-этапный GC) + `packages/media`, удаление `packages/media-publication` и 3 медиа-файлов `app/Publication/` |
| [P06](phases/P06.md) | 2. Платформа | P04, P05 | K07 | J02, J04 | — | `packages/content` (`cms_documents`/`variants`/`Blueprints` AST из `studio-pickup` + `tools/schema`), `packages/blocks` (16 блоков), `packages/render` (`studio/`), `examples/studio-pickup-demo` |
| [P07](phases/P07.md) | 2. Платформа | P06 | K07 | J02, J03 | — | `packages/publication` (`pub_releases`/`heads`/`routes` 1536B NFC + deferred trigger), CTE impact, 301/410, SEO |
| [P08](phases/P08.md) | 3. Продукты и UI | P04, P07 | K02, K05 | J09 | — | `packages/extensions` (lease CAS, fail-closed) и `packages/forms` (compact-модуль на `operations`/`notifications`/`webhooks`) |
| [P09](phases/P09.md) | 3. Продукты и UI | P07, P08 | K04, K08 | J03, J06 | — | `core/panels`, `AdminPanelProvider` с `PackmanFilamentPlugin` + `AzGuardPlugin::enforce(true)` + alias `'packman.panel'`, все экраны на `AzGuard\Filament\Concerns\Authorizes*`, полное удаление `app/Bridge/`, `app/Publication/`, `PublicationBindings.php`, compat-фасадов `Sites\*` и 7 legacy `*FilamentPlugin` |
| [P10](phases/P10.md) | 3. Продукты и UI | P09 | K09 | J08, J09 | [UR-04](specs/upstream-requests/UR-04-commerz.md) | `products/store/core` (0 `FlexCMS\*`), `products/store/cms-bridge`, 4 аддона, `examples/store-demo`, `products/chat` (фикс 3 багов + `ChatomMigrationResolver`) |
| [P11](phases/P11.md) | 4. Приёмка | P07, P10 | K10 | J10 | — | `packages/migrate` (`SiteBundle` v2, WordPress WXR, Bitrix, 1C CommerceML) + полный PITR-трек `J10` (`J8-A` / `J8-B`) |
| [P12](phases/P12.md) | 4. Приёмка | P09, P11 | K01–K10 | J01–J10 | — | Финальная сборка 4 `editions/`, детерминированный `release-check`, 0 allowlist в `tests/Arch/*`, полный прогон `J01`–`J10`, закрытие релиза |

## 4. Матрица нулевого разлома билда (Strangler-последовательность)

| Старый символ / пакет | Кто на него ссылается | Стратегия совместимости | Фаза полного удаления |
|---|---|---|---|
| `extra/corex/*` | Root `composer.json` | Перенос в `core/` и `extra/vendors/` с обновлением path-репозиториев в одном коммите | [P01](phases/P01.md) |
| `packages/delivery/src/Schema/*` | `app/Bridge/Boot`, `storefront`, `content`, `studio-pickup` | Тонкий реэкспорт-адаптер `FlexCMS\Delivery\Schema\*` → `CoreX\Schema\*` до `P04` | [P04](phases/P04.md) |
| `FlexCMS\Sites\*` (`SiteScope`, `Viewer`, `Denied`, `SiteUser`, `Authorize`) | 30+ файлов в `content`, `publication`, `forms`, `extensions`, `storefront`, `chat`, `app/` | В `P04` создаётся чистый `packages/site`; старые `packages/sites` классы, которые ещё нужны `P08`/`P09`/`P10`, остаются **только** как `@deprecated` тонкие делегаты в `app/Compat/LegacySites/` (не в `packages/site`!), с явным счётчиком ссылок, уменьшаемым в `P05`→`P06`→`P07`→`P08`→`P09`→`P10` | [P10](phases/P10.md) (для `storefront`/`chat`), всё остальное в [P09](phases/P09.md) |
| `packages/media-publication` | `content`, `publication`, `app/Publication/` | Переключаются на `core/media` + `packages/media` в той же фазе `P05` (атомарно внутри `P05`) | [P05](phases/P05.md) |
| `packages/studio-pickup` | `app/Publication/StudioPoints.php`, `tests/Feature/*` | `Blueprints` переносятся в `packages/content`; домен переходит в `examples/studio-pickup-demo` с обновлением `composer.json` и `phpunit.xml` в `P06` | [P06](phases/P06.md) |
| `app/Bridge/*`, `app/Publication/*`, `PublicationBindings.php` | Filament-тесты и роуты `/admin` | Живут до замены всех экранов и включения `AzGuardPlugin::enforce(true)` в `P09` | [P09](phases/P09.md) |
| `packages/storefront`, `packages/chat` | `phpunit.xml`, `editions/store` | Заменяются на `products/store/*` и `products/chat` атомарно в `P10` | [P10](phases/P10.md) |

## 5. Политика upstream-заявок (`A1`)

Ни одна из фаз `P01`–`P12` не имеет права редактировать `extra/vendors/`. Все 4 заявки в [specs/upstream-requests/](specs/upstream-requests/README.md) являются **неблокирующими** (для каждой зафиксирован чистый host-fallback в `core/`/`packages/`/`config/`), а при выходе нового upstream-тега синхронизируются отдельной задачей `composer vendor:sync`.
