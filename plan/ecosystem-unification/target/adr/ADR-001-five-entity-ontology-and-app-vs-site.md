# ADR-001: Онтология 5 сущностей и разделение `App` / `Site`

- **Статус:** Принято (`Q02=A`, `D01` в [DECISION-REGISTER.md](../DECISION-REGISTER.md))
- **Связанные контракты:** [K01](../specs/contracts/K01-five-entity-ontology-and-layer-boundaries.md), [K03](../specs/contracts/K03-app-descriptor-and-site-separation.md)
- **Связанные спецификации:** [TAXONOMY-AND-TOPOLOGY.md](../TAXONOMY-AND-TOPOLOGY.md), [GLOSSARY.md](../GLOSSARY.md)
- **Связанные фазы:** [P01](../phases/P01.md), [P05](../phases/P05.md)

## Контекст

`Site` (CMS-канал веб-доставки) и `App` (развёртываемая единица композиции модулей) решают разные задачи. Аудит Opus #1 показал, что в черновике связь `App → 1..N Sites` существовала только на схеме — в коде отсутствовали `ExecutionContext::$appId`, `site_sites.app_id` и порядок `Host → App → Site`.

## Решение

1. Зафиксировать 5 канонических сущностей: **`App`** (`AppDescriptor`, `rt_apps`), **`Site`** (`site_sites`), **`Module`** (`ModuleDefinition` + `ModuleContract`), **`Component`** (`SsrBlock` | `AdminWidget` | `SpaPlacement`, 0 таблиц), **`Package`** (`extra.flexcms.layer`: `foundation|platform|cms`).
2. Сохранить `Site` **отдельно** от `App`: `packages/site` остаётся в слое `cms` и не подключается в не-CMS клетках.
3. Закрыть связь в коде:
   - добавить обязательный `public string $appId` в `ExecutionContext` (во всех проекциях и `equals()`);
   - добавить `site_sites.app_id uuid NOT NULL` (без межмодульного FK);
   - закрепить порядок маршрутизации: **сначала `Host → App`, затем внутри `App` → `site_bindings` (`421 Misdirected Request`)**.
4. `topology` задаётся глобально на инсталляцию (`bootstrap/cache/flex-topology.php`), а не в `rt_apps`.

## Последствия

- **Плюсы:** 0 оверхеда сайтов в не-CMS клетках; однозначный резолв каскада `global → tenant → app → site`.
- **Цена:** обязательная передача `appId` в `ExecutionContext` и `site_sites.app_id`.
