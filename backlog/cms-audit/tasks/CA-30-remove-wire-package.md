# CA-30. Удалить пакет `core/wire` и обновить редакции

**Приоритет:** P1. **Зависимости:** `CA-27`, `CA-28`, `CA-29`. **Владельцы:** `core/wire`, `editions/*`.

## Объём

- Удалить `core/wire` целиком.
- Убрать `flexcms/wire` из root `composer.json`, `core/{operations,runtime,outbox}`, всех трёх `editions/*/composer.json` и `editions/platform-core/edition.json`.
- Пересобрать `config/platform/{origins.json,repository.sha256,locks.json}` через `lock-editions.php`.

## Приёмка

- `PlatformDistDeterminismTest`, `CorePackagesSmokeTest`, `FullInstallerTest` (не от root), `vendor-verify`, `qa`, `pg`.
