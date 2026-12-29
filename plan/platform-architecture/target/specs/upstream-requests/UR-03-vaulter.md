# UR-03: `vaulter` — исправление ключа конфига `ContentScanner` в `MediaModule`

- **Upstream-репозиторий:** `/home/vostrikov/projects/packages/vaulter` (текущий пин: `1.0.0` @ `a33f01e3`)
- **Статус:** Неблокирующая (подтверждённый реальный баг, обход в `core/media`)
- **Связанные фазы:** [P05](../../phases/P05.md)

## Подтверждённый дефект в текущем коде

В `extra/vendors/vaulter/packages/media/src/MediaModule.php` (строка 137) метод `providedCapabilities()` связывает опциональный `ContentScanner::class` со старым ключом конфигурации **`'vaulter-drive.scan.scanner'`** вместо **`'vaulter-media.scan.scanner'`**, а в `config/vaulter-media.php` ключ `scan.scanner` отсутствует.

## Что ALREADY есть (не запрашивать!)
- `BlobStore`, `BlobPins` (`ownerType` regex `^[a-z][a-z0-9_-]*\.[a-z0-9_.-]+$`), `BlobGarbageCollector` (2-фазный `SERIALIZABLE` + retry `40001`), `BlobReconciler`, `BlobScrubber`.
- `ClamAvContentScanner` (`MIN_VERSION = '1.5.5'`, `zINSTREAM`).
- `DedupScope`, `BlobScope`, `KeyManagementPort`, `SegmentedSecretStreamCipher`, `EncryptedReadStream`.
- `DirectContentUrlSigner` SPI (реализация специально остаётся на стороне хоста `packages/media`).

## Точечный запрос в upstream

1. В `vaulter/packages/media/src/MediaModule.php:137` заменить `'vaulter-drive.scan.scanner'` на `'vaulter-media.scan.scanner'`.
2. В `vaulter/packages/media/config/vaulter-media.php` добавить секцию `'scan' => ['scanner' => null]`.
3. Добавить тест в `vaulter/packages/media/tests/` на разрешение `ContentScanner` из `vaulter-media.scan.scanner`.

## Fallback в монорепо до выхода upstream-релиза
`CoreX\Media\MediaServiceProvider::register()` явно биндит `Vaulter\Media\Contracts\Content\ContentScanner` на `ClamAvContentScanner` (или `NullContentScanner` в unit-тестах), не полагаясь на сломанный маппинг `MediaModule::providedCapabilities()`.

## Критерий закрытия
- После синхронизации нового тега `vaulter` через `composer vendor:sync` удалить временный явный fallback-бинд из `MediaServiceProvider` (оставив только конфигурацию `config/vaulter-media.php`).
