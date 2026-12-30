# ADR-011: Подписанный `type: "artifact"` `platform-dist` и единые имена вендоров

- **Статус:** Принято (`D14`, `Q07`; каноническое имя вендоров подтверждается в `M01` в [DECISION-REGISTER.md](../DECISION-REGISTER.md))
- **Связанные контракты:** [K11](../specs/contracts/K11-platform-dist-and-repo-extraction.md)
- **Связанные спецификации:** [REPO-EXTRACTION-MAP.md](../REPO-EXTRACTION-MAP.md)
- **Связанные фазы:** [P01](../phases/P01.md), [P08](../phases/P08.md), [P10](../phases/P10.md)

## Контекст

Аудит Opus #4 выявил 3 фатальных бага дистрибуции: (1) split-brain имён вендоров (`sync-vendors.php` переписывает в `packman/*`, а `flexcrm` требует `axiomasoft/packman*` → дублирующая установка и конфликт PSR-4 классов); (2) `type: "artifact"` игнорирует `packages.json` и требует `"version"` внутри `composer.json` каждого `.zip`, а `EditionDistBuilder.php` паковал только `core/*` и хардкодил `file:///dist/`; (3) отсутствие жизненного цикла ключей подписи и не-герметичность сборки из working tree.

## Решение

1. **Убрать `rewrite.packages` и `rewrite.plugin_ids` в `sync-vendors.php`** — все репозитории используют единые канонические Composer-имена вендоров (см. `M01`, default `axiomasoft/*`).
2. **Единственный локальный канал — Composer `type: "artifact"`:** сборка `build-platform-dist.php` строго из `git archive <source_commit>` (отказ на dirty tree), упаковывает **и `core/*`, и `packages/*`** по allowlist, проставляет `"version"` и удаляет `"repositories"` внутри каждого `.zip`, пишет атомарно (tmp + rename).
3. **`packages.json`** оставляется только для `PubHub` (абсолютные HTTPS URL) и **подписывается наравне с `manifest.json`**.
4. **Пайплайн `build` (unsigned, байт-сравнение двух прогонов) → `sign`** с domain-separation префиксом `flexcms.platform-dist.v1\0`. Публичные ключи коммитятся в `flexcms/trust/keys.json` и закрепляются в `flexcrm/architecture/manifests/platform-trust.json`; `dev-*` ключи отвергаются в prod.
5. Разделить манифест вендоров на `composer_vendors` (5) и `npm_vendors` (1, `themeply`).

## Последствия

- **Плюсы:** нулевой split-brain в Composer, настоящая офлайн-воспроизводимость и криптографическая проверка подписи без `PubHub`.
- **Цена:** единовременный отказ от переписывания имён в `sync-vendors.php` и пересборка `composer.lock` в `P01`.
