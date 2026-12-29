# K07 · `Blueprints`, `Draft → Revision → Release` и каскад `Render`

- **Версия:** 2.0 · **Владелец:** `packages/content` + `packages/blocks` + `packages/render` + `packages/publication`
- **ADR:** [ADR-005](../../adr/ADR-005-content-model-blueprints-and-three-layer-storage.md), [ADR-006](../../adr/ADR-006-blocks-themes-studio-layer-and-visual-editor.md)
- **DDL:** [04-content-blueprints-publication.md](../ddl/04-content-blueprints-publication.md) · **Классы:** [05-content-blueprints-pub-render.md](../classes/05-content-blueprints-pub-render.md)
- **Эталонный вектор:** [document-and-release.json](../../golden-vectors/document-and-release.json)
- **Маршруты:** [J02](../../journeys/J02-authoring-blueprints-and-publish.md), [J03](../../journeys/J03-shared-sections-visual-editor-and-octane.md), [J04](../../journeys/J04-render-themes-studio-and-blocks.md)
- **Фазы:** [P06](../../phases/P06.md), [P07](../../phases/P07.md)

## 1. Лестница `Draft → Revision → Release`

1. **`Draft` (`cms_drafts`):**
   - Сохраняется условным `UPDATE ... WHERE version = :expected AND operation_key <> :key`.
   - При 0 обновлённых строк: перечитать под `FOR UPDATE` — отличить exact replay, потерю прав (`403`) и конфликт (`409 version_conflict`).
   - Круговой прогон через форму Filament **обязан** сохранять неизвестные форме поля, явный `null`, `false`, `0` и `[]`.
2. **`Revision` (`cms_revisions` + `cms_references`):**
   - Монотонная нумерация per `(installation_id, site_id, document_id, locale)`. Никогда не переиспользуется.
   - `cms_references` пишется в одной транзакции с ревизией и **обязан** совпадать как **мультимножество** (с учётом дублей и кратности цепочек) с полным обходом документа. Расхождение индекса блокирует `Release`.
3. **`Release` (`pub_releases` + `pub_release_heads` + `pub_routes`):**
   - Цепочка: `release_no = 1` (`base_release_no IS NULL`) либо `base_release_no = release_no - 1`. Откат к старой ревизии создаёт **новый** `release_no`.
   - Анализ влияния (impact) использует CTE `jsonb_to_recordset(:revision_map)` строго по `manifest` целевого релиза (ссылки из старых ревизий не протекают).
   - Переключение указателя: `UPDATE pub_release_heads SET release_no = :next WHERE ... AND release_no IS NOT DISTINCT FROM :base RETURNING release_no`.
   - В одной транзакции: `pub_releases` + `pub_routes` + flush deferred-триггера `pub_routes_redirect_ck` + `cms_med_placements.first_published_at` + `sys_audit_log` + outbox-событие `publication.released` v1.
   - **Потеря outbox-сообщения прогрева НЕ меняет видимое поколение:** origin всегда читает `pub_release_heads` напрямую.

## 2. Контракт маршрутизации `pub_routes`

- `octet_length(normalized_path) BETWEEN 1 AND 1536`, `IS NFC NORMALIZED`, начинается с `/`, без `//`, без хвостового `/` (кроме `/`).
- `pub_routes_external_uq (installation_id, site_id, release_no, normalized_path)` исключает кросс-локальную коллизию полного URL.
- Частичный индекс `pub_routes_canonical_uq` гарантирует не более одного `canonical` на `(site, locale, release, owner, target)`.
- Отложенный триггер `pub_routes_redirect_ck` (`DEFERRABLE INITIALLY DEFERRED`, SQLSTATE `23514 missing_canonical`) гарантирует, что каждый `redirect` указывает на реально существующий `canonical` в том же релизе (0 цепочек редиректов!).
- HTTP-ответы: `canonical` → `200`, `redirect` → `301`, `gone` → `410`, неизвестный путь → `404`, сбой чтения `pub_release_heads` → `503`.

## 3. Контракт `Blueprints` (0 runtime DDL)

- Из `/admin` сохраняется **только** `FormProposal` с `baseDigest`. Любая попытка выполнить DDL из веб-запроса отклоняется исключением `web_ddl_forbidden`.
- Студийный конвейер: `ProposalImporter` → unified diff (`git apply --check`) → `ProposalPhpAstVerifier` (чистый `nikic/php-parser`, запрещены `eval`/`include`/`shell_exec`) → `ChangePlan` → `PackmanMigration`.

## 4. 4-слойный каскад `Render` (`studio/`)

1. Порядок слоёв: `studio/{site}` → `theme(site)` → `parentTheme(site)` (ровно 1 родитель, циклы запрещены на компиляции) → `package`.
2. **Приоритет точного варианта:** сначала проверяется запрошенное имя варианта во всех 4 слоях, и лишь затем fallback. Локальный `default` не может перехватить пакетный `compact`.
3. Каждый `override.json` содержит `contractVersion` и `baseDigest`. Несовпадение слотов или устаревший `baseDigest` блокирует сборку релиза до переключения трафика.
4. Runtime-бюджет контентной страницы: **`catalogScans = 0`**, **0 обязательного JS**, **0 вызовов Node.js**.
