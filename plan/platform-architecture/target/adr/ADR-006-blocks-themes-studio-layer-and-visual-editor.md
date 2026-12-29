# ADR-006: Блоки, темы, слой `studio/` и двухконтурный Visual Editor

- **Статус:** Принято (v2)
- **Связанные контракты:** [K07](../specs/contracts/K07-content-blueprints-publication-and-render.md), [K08](../specs/contracts/K08-admin-filament5-ux-and-safety.md)
- **Связанные спецификации:** [05-content-blueprints-pub-render.md](../specs/classes/05-content-blueprints-pub-render.md), [ADMIN-UX-MAP.md](../ADMIN-UX-MAP.md)
- **Связанные маршруты:** [J03](../journeys/J03-shared-sections-visual-editor-and-octane.md), [J04](../journeys/J04-render-themes-studio-and-blocks.md)
- **Связанные фазы:** [P06](../phases/P06.md), [P07](../phases/P07.md), [P09](../phases/P09.md)

## Контекст

`packages/render` уже чист (0 зависимостей от `FlexCMS\Sites\*`, `Delivery`, `CoreX`), но 16 базовых блоков вшиты в `packages/content/blocks/`, а в документах и коде плавают названия каталога кастомизации (`projects/`, `studio/`). Также в Livewire 4 использование `@island` вокруг инспектора блоков с модалками порождает гонку last-response-wins при быстром переключении блоков.

## Решение

1. **Вынести 16 базовых блоков в отдельный пакет `packages/blocks` (`FlexCMS\Blocks\`):**
   - `packages/content` отвечает только за документы, `Blueprints`, черновики и ревизии; `packages/blocks` — чистая библиотека представлений и `Definition`-классов.
   - `packages/render` остаётся полностью stateless-компилятором и Blade-рендерером (`CompileBlocks`, `ResolveVariant`, `BuildLayers`, `CheckOverride`, `CollectAssets`, `RenderPage`).
2. **Единое каноническое имя каталога кастомизации — `studio/`** (`shared/studio/` на VPS).
   - 4-слойный каскад разрешения варианта блока: `studio/{site}` → `theme(site)` → `parentTheme(site)` (ровно 1 родитель, циклы запрещены на компиляции) → `package`.
   - Приоритет выбора: сначала **точное имя варианта** по всем 4 слоям, затем fallback (локальный `default` не имеет права перехватить пакетный `compact`).
   - Каждое переопределение сопровождается `override.json` с `baseDigest` и `contractVersion`; несовпадение слотов или устаревший `baseDigest` блокирует сборку релиза.
   - **0 сканирований каталогов (`catalogScans = 0`)** в runtime: все пути и контрольные суммы компилируются в `bootstrap/cache/flex-blocks.php`.
3. **0 JS по умолчанию для контентных страниц:**
   - Статические статьи и 24 карточки рендерятся чистым серверным HTML/CSS (`@themeply/css`, Tailwind v4 OKLCH токены) без JS витрины и панели; Node.js на сервере в runtime не требуется.
   - Интерактивные виджеты подключаются точечно через проверенные манифесты ассетов `public/assets/{release}/manifest.json` с дедупликацией общих CSS/JS.
4. **Двухконтурный Visual Editor в `/admin` (защита от гонок Livewire 4):**
   - Левый контур: авторизованное превью с явным server-side binding map по `(instanceChain, itemKey)` (0 служебных меток в публичном HTML).
   - Правый контур: **дочерний Livewire 4 компонент `<livewire:flexcms-block-inspector :key="..." />`** + `Schema::lazyLoaded()` + лёгкий `JsComponent` для интерактивных контролов (фокальная точка, drag-and-drop).
   - **Категорически запрещено оборачивать инспектор блоков или области с модалками в Livewire 4 `@island`.**
   - Оптимистическая блокировка `lock_version` проверяется строго в `EditRecord::beforeSave()` с `$this->halt(true)` до `handleRecordUpdate()`, сохраняя введённые данные пользователя при конфликте.
   - Лестница слоёв показывает происхождение значения (`Код → Тема → Секция → Локально`) и различает операции «Сбросить переопределение» (`operation = reset`) и «Установить явный `null`».

## Последствия

- **Плюсы:** быстрые 0-JS контентные страницы, предсказуемое обновление поставщика блоков без тихих поломок переопределений студии, безопасный двухконтурный редактор без гонок Livewire 4.
- **Цена:** строгий шаг сборки `CompileBlocks` + `CheckOverride` и обязательные тесты 15 комбинаций каскада [J04](../journeys/J04-render-themes-studio-and-blocks.md).
