# ADR-005: Модель контента, `Blueprints` и 3-слойное хранилище PG 17

- **Статус:** Принято (v2)
- **Связанные контракты:** [K07](../specs/contracts/K07-content-blueprints-publication-and-render.md)
- **Связанные спецификации:** [04-content-blueprints-publication.md](../specs/ddl/04-content-blueprints-publication.md), [05-content-blueprints-pub-render.md](../specs/classes/05-content-blueprints-pub-render.md)
- **Связанные маршруты:** [J02](../journeys/J02-authoring-blueprints-and-publish.md), [J03](../journeys/J03-shared-sections-visual-editor-and-octane.md)
- **Связанные фазы:** [P06](../phases/P06.md), [P07](../phases/P07.md)

## Контекст

Текущий `packages/content` хранит только плоские `cms_nodes` (`page`/`section`/`menu`), а полноценный code-first движок схем типов (`Field`, `TypeDefinition`, `SchemaSnapshot`, `ChangePlan`, `FormProposal`, `ProposalDiffBuilder`, `ProposalPhpAstVerifier`, `ProposalImporter`) оказался заперт внутри учебного пакета `packages/studio-pickup` и `tools/schema/CompileType.php`. В то же время clean-slate PG 17 (решение A2) позволяет сразу спроектировать единую модель документов, вариантов, редакций и релизов без компромиссов совместимости со старой схемой.

## Решение

1. **Извлечь `Blueprints` и off-web AST-компилятор внутрь `packages/content` (`FlexCMS\Content\Blueprints\`):**
   - Перенести 11 универсальных классов из `packages/studio-pickup/src/{Types,Schema,Exceptions,Queries}/` + `tools/schema/CompileType.php`.
   - Убрать хардкод `FORBIDDEN_SHIPPING_NAMES` (вынести в инжектируемый `FieldNamePolicy`) и хардкод `PickupPointType` в `ProposalPhpAstVerifier`.
   - Сам доменный пример `studio-pickup` уходит в dev-only `examples/studio-pickup-demo/`.
   - **Никакого runtime DDL из веб-запросов (`/admin`):** панель формирует только `FormProposal`, который студия прогоняет через `ProposalImporter` → unified diff → `ProposalPhpAstVerifier` (чистый `nikic/php-parser` без `eval`/`include`) → `PackmanMigration`.

2. **3-слойное хранилище PG 17:**
   - **Слой 1 (высоконагруженные сущности / каталоги / `Blueprints`):** физические code-first таблицы `ct_{handle}` с типизированными колонками, B-tree/composite индексами и CHECK-ограничениями.
   - **Слой 2 (расширяемые поля редакций/сайтов):** `core/custom-fields` (`sys_attribute_*`) с `scope_id`, `FieldVisibility` и PG 17 `GIN (jsonb_path_ops)`.
   - **Слой 3 (иерархические документы и редакции):**
     - `cms_documents` — стабильная идентичность (`UUIDv7 document_id`, `kind IN ('page','section','menu','global')`, `site_id`, `lock_version`).
     - `cms_document_variants` — локализованный вариант `(site_id, document_id, locale)` с метаданными, SEO-полями и `GIN (jsonb_path_ops)`.
     - `cms_drafts` — рабочий черновик с CAS по `version` и короткой памятью повтора `(operation_key, input_hash)`.
     - `cms_revisions` — неизменяемые монотонные снимки (`revision bigint`), никогда не переиспользуемые.
     - `cms_references` — производный обратный индекс ссылок (`ordinal`, `location`, `kind`, `target`, `field_id`), **обязательно равный мультимножеству полного обхода документа**.

3. **Единая 3-шаговая публикационная лестница `Draft → Revision → Release`:**
   - `pub_releases` — неизменяемая запись релиза сайта (цепочка `base_release_id = release_no - 1`, `UQ (site_id, operation_key)`, `UQ (event_id)`, `manifest` jsonb).
   - `pub_release_heads` — атомарный указатель активного релиза (`UPDATE ... WHERE release_no IS NOT DISTINCT FROM :base RETURNING release_no`).
   - `pub_routes` — полная карта адресов релиза с PG 17 инвариантами Wave 1: `octet_length(normalized_path) BETWEEN 1 AND 1536`, `IS NFC NORMALIZED`, `pub_routes_external_uq` (защита от кросс-локальных коллизий), частичный `pub_routes_canonical_uq` и отложенный триггер `CREATE CONSTRAINT TRIGGER pub_routes_redirect_ck ... DEFERRABLE INITIALLY DEFERRED`.
   - Анализ влияния (impact) использует CTE `WITH selected AS (SELECT * FROM jsonb_to_recordset(:revision_map) ...)` — исторические ссылки из старых ревизий никогда не протекают в новый релиз.

## Последствия

- **Плюсы:** быстрый SQL по `ct_{handle}`, гибкость JSONB + `core/custom-fields`, гарантированная целостность графа ссылок и редиректов прямо на уровне PG 17, нулевой runtime DDL.
- **Цена:** строгий конвейер компиляции `Blueprint` и обязательная проверка мультимножества `cms_references` перед каждым `Release`.
