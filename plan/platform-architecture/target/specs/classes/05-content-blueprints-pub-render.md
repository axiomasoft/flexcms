# Классы 05: `content`, `Blueprints`, `blocks`, `render` и `publication`

> Связанные спецификации: [04-content-blueprints-publication.md](../ddl/04-content-blueprints-publication.md), [K07](../contracts/K07-content-blueprints-publication-and-render.md). Фазы: [P06](../../phases/P06.md), [P07](../../phases/P07.md).

## 1. `packages/content` (`FlexCMS\Content\`)

| Подсистема / класс | Ключевые методы | Источник / изменения |
|---|---|---|
| `Documents\DocumentManager` | `create()`, `updateVariant()`, `move()`, `delete()` | Над `cms_documents` (`UUIDv7`) + `cms_document_variants` |
| `Editing\SaveDraft` | `handle(ExecutionContext, DraftPatch): DraftReceipt` | CAS `version = :expected AND operation_key <> :key` + сохранение неизвестных полей, `null`, `false`, `0`, `[]` |
| `Editing\SealRevision` | `handle(ExecutionContext, RevisionRequest): RevisionKey` | Атомарная запись `cms_revisions` + всех `cms_references` (проверка мультимножества!) |
| `Editing\PageDraftMapper`, `ResolveField` | `toForm()`, `patch()`, `handle()` | Лестница слоёв + отличие `operation = reset` от явного `null` |
| `Documents\CollectReferences` | `handle(ValidatedDocument): ReferenceSet` | Детерминированный обход для `cms_references` |
| `Blueprints\Field`, `Blueprints\TypeDefinition` | Immutable DSL типов (`text`, `integer`, `reference`, `compositeRef`, `orderedList`) | Извлечено из `packages/studio-pickup/src/Types/`; `FORBIDDEN_SHIPPING_NAMES` вынесен в `FieldNamePolicy` |
| `Blueprints\Compiler\{SchemaSnapshot,ChangePlan,FormProposal,ProposalDiffBuilder,ProposalPhpAstVerifier,ProposalImporter,CompileType}` | `compile()`, `verifyAst()`, `buildDiff()` | Извлечено из `packages/studio-pickup/src/Schema/` + `tools/schema/CompileType.php`; убран хардкод `PickupPointType`; 0 runtime DDL |
| `Blueprints\Snapshots\{RecordSnapshot,ConfirmedSnapshot,ExpectedSourceDigest,SnapshotCheck,HistoricalSnapshotLoader}` | `confirm()`, `verifyDigest()` | Обобщённый снимок коллекций (без полей `city`/pickup) |
| `Contracts\MediaUsageVerifier` | `isApproved(ExecutionContext, string $fileId): bool` | Обобщён из `PhotoUsageVerifier` |

## 2. `packages/blocks` (`FlexCMS\Blocks\`) — 16 базовых блоков

- Выносятся из `packages/content/blocks/` в отдельный чистый пакет без зависимостей от `publication`/`store`/`chat`.
- Каждый блок содержит `Definition.php`, `views/*.blade.php`, `assets/*`, `lang/ru.php`, `tests/ContractTest.php`.
- `packages/content` не хранит Blade-шаблоны блоков.

## 3. `packages/render` (`FlexCMS\Render\`) — stateless

| Класс | Сигнатуры | Инвариант |
|---|---|---|
| `CompileBlocks` | `handle(ReleaseInputs): BlockRegistry` | Запись `bootstrap/cache/flex-blocks.php`; 0 `catalogScans` в runtime |
| `Themes\BuildLayers` | `handle(SiteRef, ThemeSelection, BlockRegistry): ViewLayers` | Порядок: `studio/{site}` → `theme` → `parentTheme` (1 родитель) → `package` |
| `Themes\CheckOverride` | `handle(OverrideDescriptor, ViewContract): CompatibilityEntry` | Сверка `baseDigest` и обязательных слотов из `override.json` |
| `ResolveVariant` | `handle(ViewLayers, array $allowFallback, int $contract, ?string $requested): ResolvedView` | Точное имя варианта побеждает по всем 4 слоям раньше fallback |
| `Assets\CollectAssets` | `handle(ReleaseAssets, SelectedViews): AssetList` | Дедупликация общих CSS/JS по `public/assets/{release}/manifest.json` |
| `RenderPage` | `handle(SiteRef, PagePresentation, RenderMode): RenderedPage` | 0 JS на статических статьях; служебные метки превью отсутствуют в публичном HTML |

## 4. `packages/publication` (`FlexCMS\Publication\`)

| Класс | Сигнатуры | Критический инвариант |
|---|---|---|
| `PrepareRelease` | `handle(ExecutionContext, ChangeSet): ReleaseCandidate` | Расчёт без изменения `pub_release_heads` |
| `CompareImpact` | `handle(ExecutionContext, BeforeAfter): ImpactReport` | CTE `jsonb_to_recordset(:revision_map)` по точному `manifest` + проверка мультимножества `cms_references` |
| `Routes\CompileRoutes` | `handle(SiteRef, CandidateDocs, RouteContributions): RouteMap` | `MAX_PATH_BYTES = 1536`, NFC, защита от кросс-локальных коллизий и циклов редиректов |
| `PublishRelease` | `handle(ExecutionContext, PublishInput): ReleaseReceipt` | Единственный писатель `pub_release_heads` (`IS NOT DISTINCT FROM :base`); flush отложенного триггера `pub_routes_redirect_ck`; outbox-событие `publication.released` v1 |
| `PrepareExtensionFallback` | `handle(ExecutionContext, FallbackRequest): ReleaseCandidate` | Скрытие блока при отключении расширения; возврат только явным новым `PublishRelease` |
| `Queries\ResolvePage` | `handle(ExecutionContext, PageRequest): PageView` | Единственный источник данных для PHP, Blade и HTTP v1 (0 внутренних HTTP-вызовов) |
| `Seo\{SitemapGenerator,RobotsGenerator}` | `generate(ExecutionContext, ReleaseRef): string` | Только `pub_routes.kind = 'canonical' AND indexable = true` |
| `Http\V1\ReadPage` | `__invoke(Request): JsonResponse` | Работает через `core/operations` (`LocalFastRead`, `default-deny`) |

## 5. `packages/studio-pickup` → `examples/studio-pickup-demo/`
- Все доменные файлы (`PickupPointType`, `PickupPointFields`, `PointRows`, `BackfillDistrict`, `DistrictReconciler`, `PickupPoints` блок, `cst_*` миграции, фикстуры `v1`/`v1-code`) переносятся в dev-only `examples/studio-pickup-demo/` и исключаются из prod-сборок `editions/*`.
