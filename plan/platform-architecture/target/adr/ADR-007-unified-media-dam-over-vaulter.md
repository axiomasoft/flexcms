# ADR-007: Единая вертикаль Media/DAM поверх `Vaulter` и `core/media`

- **Статус:** Принято (v2)
- **Связанные контракты:** [K06](../specs/contracts/K06-media-dam-delivery-and-svg-security.md)
- **Связанные спецификации:** [03-media-dam.md](../specs/ddl/03-media-dam.md), [04-media-dam.md](../specs/classes/04-media-dam.md)
- **Связанные заявки upstream:** [UR-03](../specs/upstream-requests/UR-03-vaulter.md)
- **Связанные маршруты:** [J05](../journeys/J05-media-dam-isolation-svg-and-revoke.md)
- **Связанные фазы:** [P05](../phases/P05.md)

## Контекст

Текущая связка `vaulter/media` → `corex/media` → `packages/media-publication` (33 файла) + 3 медиа-адаптера в `app/Publication/` страдает избыточной абстракцией «грантов публикации» (`PrepareGrant`, `ConfirmGrantUses`, `ReadGrantedImage`, `ReleaseGrantPin`, `GrantRef`). При этом сам `vaulter/media` **уже содержит** зрелое CAS-ядро (`BlobStore`, `BlobPins`, `BlobGarbageCollector`, `BlobReconciler`, `BlobScrubber`, `ClamAvContentScanner`, `DedupScope`, `KeyManagementPort`, `SegmentedSecretStreamCipher`), и в `extra/vendors/vaulter` вносить локальные правки запрещено (решение A1).

Кроме того, аудит выявил реальный баг в `Vaulter\Media\MediaModule::providedCapabilities()` (строка 137): маппинг `ContentScanner::class` указывает на устаревший ключ конфига `'vaulter-drive.scan.scanner'` вместо `'vaulter-media.scan.scanner'` (зафиксировано в [UR-03](../specs/upstream-requests/UR-03-vaulter.md); до исправления в upstream `core/media` явно биндит `ClamAvContentScanner` напрямую).

## Решение

1. **Единая 3-слойная вертикаль без дублирования `Vaulter`:**
   - **Слой байтов (`extra/vendors/vaulter/packages/media`, read-only):** `v_blobs`, `v_blob_references`, `BlobStore`, `BlobPins` (`ownerType` формата `^[a-z][a-z0-9_-]*\.[a-z0-9_.-]+$`), `BlobGarbageCollector` (2-фазный `SERIALIZABLE` + retry `40001`), `BlobReconciler`, `BlobScrubber`, `ClamAvContentScanner` (`MIN_VERSION = '1.5.5'`).
   - **Слой DAM-ядра (`core/media`, `CoreX\Media\`):** расширяет существующие `med_files`, `med_relations`, `med_operations`, `med_conversions` таблицами `med_folders`, `med_tags`, `med_file_tags` и **`med_tombstones`** (внеполосный журнал отзывов с `restore_epoch`, `scope_type`, `scope_id`, `asset_id` — живёт в `core/media`, не требуя правок в `vaulter`). Реализует 3 режима видимости (`public | protected | private`), статус (`active | quarantined | revoked`), фокальную точку (`focal_x/y`), `search_tsv` (`pg_trgm`), `ImageProcessor` (`VipsDriver` | `GdDriver` | `ImgproxyDriver`), 5-слойный SVG-санитайзер, pre-decode лимиты, `AssetUsageProvider`, `DeletionBlocker`, `RevokeAsset`, 5-этапный GC и команду `corex:media:replay-tombstones --epoch={N}`.
   - **Слой веб-доставки CMS (`packages/media`, `FlexCMS\Media\`):** `cms_med_placements`, `cms_med_presets`, SEO-маршруты `/media/p/`, `/media/s/`, `/media/x/`, `/files/`, Blade-компонент `<x-fx-image>`, CDN Purge адаптеры, реализация `DirectContentUrlSigner` SPI из `vaulter/media`, эталонный конфиг `docs/deploy/nginx-media.conf`.
   - **Полная ликвидация:** `packages/media-publication` (33 ф.), `app/Publication/{ActiveImageUses,PreparePageImages,media-restrictions.php}` и концепция `GrantRef`.

2. **Общие байты, раздельные URL и статусы:**
   - Дедупликация байтов через `BlobScope` в `Vaulter` разрешена; публичные URL **никогда** не содержат сырой SHA-256:
     `/media/p/{site}/{short_id}/v{ver}-{spec_hash}/{slug}-{w}w.{ext}`.
   - Отзыв ассета на сайте A пишет запись в `med_tombstones` с `(scope_id = A)` и НЕ затрагивает сайт B с тем же SHA-256.
   - `focal_x/y` обязательно входит в `spec_hash`; `Cache-Control: immutable` запрещён на перезаписываемых алиасах `/files/*`.
   - Для `/media/s/` (`protected`) и `/media/x/` (`private`) обязательны проверка `AzGuard`, отдача через `X-Accel-Redirect` (0 PHP-буферизации) и `Bypass Cache` на CDN.
   - Коды ответов: неопубликованный/чужой/удалённый без отзыва → `404`; отозванный после публикации → `410` (включая условный `If-None-Match`/304 и откат к старому релизу); отсутствующие байты → `503`.

3. **Безопасность обработки медиа:**
   - **`ffi.enable=true` в публичном `php-fpm` категорически запрещён.** `VipsDriver` через FFI работает только в изолированном CLI-воркере очереди (либо через `vips` CLI / внешний `imgproxy`).
   - **5-слойная защита SVG:** (1) право `media.upload_svg`, (2) запрет ImageMagick для SVG, (3) отклонение `<!DOCTYPE`/`<!ENTITY` до XML-парсинга (`CVE-2026-107380`), (4) `enshrined/svg-sanitize >= 1.1.1` + чистка `<style>`/`href`/`download`, (5) вывод только через `<img src>` + Nginx `CSP: default-src 'none'; style-src 'unsafe-inline'; sandbox`.
   - **Pre-decode лимиты:** `≤ 50 MP` (на 2 ГБ VPS — `20–25 MP`), `≤ 12 000 px`, `≤ 5 каналов`; EXIF-автоповорот строго до удаления EXIF; сохранение sRGB ICC. AVIF генерируется только асинхронно.

## Последствия

- **Плюсы:** нулевое дублирование CAS-движка `Vaulter`, чистый обход бага `vaulter-drive.scan.scanner`, статическая 0%-PHP-FPM доставка публичных изображений, защищённая дедупликация с посайтовым отзывом.
- **Цена:** единовременный перенос кода в `core/media` + `packages/media` и удаление `packages/media-publication` в [P05](../phases/P05.md).
