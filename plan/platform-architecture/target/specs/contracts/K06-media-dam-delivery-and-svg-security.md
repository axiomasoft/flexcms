# K06 · Media/DAM, 3 режима доставки, SVG и отзыв с изоляцией

- **Версия:** 2.0 · **Владелец:** `core/media` + `packages/media` поверх `extra/vendors/vaulter`
- **ADR:** [ADR-007](../../adr/ADR-007-unified-media-dam-over-vaulter.md)
- **DDL:** [03-media-dam.md](../ddl/03-media-dam.md) · **Классы:** [04-media-dam.md](../classes/04-media-dam.md)
- **Upstream:** [UR-03](../upstream-requests/UR-03-vaulter.md)
- **Эталонный вектор:** [media-asset-and-tombstone.json](../../golden-vectors/media-asset-and-tombstone.json)
- **Маршруты:** [J05](../../journeys/J05-media-dam-isolation-svg-and-revoke.md) · **Фаза:** [P05](../../phases/P05.md)

## 1. Три режима видимости и URL-схема

| Режим | URL | PHP-FPM | Проверка прав | CDN-правило | `Cache-Control` |
|---|---|:---:|---|---|---|
| `public` | `/media/p/{site}/{short_id}/v{ver}-{spec_hash}/{slug}-{w}w.{ext}` | **0%** (статика) | При публикации | Кэшировать | `public, max-age=31536000, immutable` |
| `public` (алиас) | `/files/{site}/{slug}.{ext}` | **0%** (статика) | При публикации | Кэшировать | **БЕЗ `immutable`** (`max-age=3600, must-revalidate`) |
| `protected` | `/media/s/{site}/{short_id}/v{ver}-{spec_hash}/{slug}-{w}w.{ext}` | `X-Accel-Redirect` | `AzGuard` + `med_tombstones` | **Bypass Cache** | `private, no-store` |
| `private` | `/media/x/{site}/{short_id}/{file}` | `X-Accel-Redirect` | `AzGuard` + `med_tombstones` | **Bypass Cache** | `private, no-store` |

- **Правило URL:** публичный URL **никогда** не содержит сырой SHA-256 блоба.
- **Фокальная точка:** `focal_x/y` (0.0000..1.0000) обязательно входит в `spec_hash` варианта — изменение фокальной точки меняет URL и сбрасывает кэш.

## 2. Семантика статусов при чтении

| Состояние | HTTP | Примечание |
|---|---:|---|
| Активный разрешённый вариант | `200` | Проверен `size_bytes`, MIME, без EXIF |
| Неопубликован, чужой сайт, удалён без отзыва | `404` | 0 байт, не раскрывает существование |
| Отозван после публикации (`med_tombstones` с `(scope_id, file_id)`) | **`410`** | 0 байт, даже при условном `If-None-Match` (304) и откате к старому `Release` |
| Отсутствуют байты в `Vaulter` | `503` | Лог тревоги в `flex:doctor` |

## 3. Дедупликация и изолированный отзыв

- В `v_blobs` байты дедуплицируются по `BlobScope`.
- Отзыв `RevokeAsset` на сайте A вставляет строку в `med_tombstones` с `scope_id = A` и помечает `med_files.status = 'revoked'` **только для сайта A**; сайт B с тем же SHA-256 продолжает отдавать `200` без пересоздания файла.
- После PITR-восстановления `corex:media:replay-tombstones --epoch={N}` повторно применяет все записи `med_tombstones` — отозванный ассет не может «воскреснуть».

## 4. Безопасность загрузки и обработки

1. **Запрет `ffi.enable=true` в публичном `php-fpm`!** `VipsDriver` через FFI работает только в изолированном CLI-воркере очереди (либо `vips` CLI / внешний `imgproxy`).
2. **Pre-decode лимиты:** `≤ 50 MP` (на 2 ГБ VPS — `20–25 MP`), `≤ 12 000 px`, `≤ 5 каналов`. EXIF-автоповорот выполняется строго **до** удаления EXIF; sRGB ICC сохраняется.
3. **AVIF** генерируется только асинхронно (в фоне или через `imgproxy`).
4. **5-слойная защита SVG:**
   - Слой 1: явное право `AzGuard` `media.upload_svg`.
   - Слой 2: запрет передачи SVG в ImageMagick.
   - Слой 3: отклонение `<!DOCTYPE` / `<!ENTITY` **до** запуска XML-парсера (`CVE-2026-107380`).
   - Слой 4: `enshrined/svg-sanitize >= 1.1.1` + дополнительная чистка `<style>`, `href`, `xlink:href`, `download`, `foreignObject`.
   - Слой 5: вывод только через `<img src>` + Nginx заголовок `Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; sandbox`.
5. **5-этапный GC:** soft-delete (`deleted_at`) → pre-check (`AssetUsageProvider` + `DeletionBlocker`) → `BlobPins::releaseOwner()` → `BlobGarbageCollector::collect()` (2-фазный `SERIALIZABLE`) → аудит-лог.
