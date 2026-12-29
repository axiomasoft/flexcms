# J05 · Media/DAM, изоляция отзывов, SVG и 5-этапный GC

- **Контракты:** [K06](../specs/contracts/K06-media-dam-delivery-and-svg-security.md)
- **Эталон:** [media-asset-and-tombstone.json](../golden-vectors/media-asset-and-tombstone.json) · **Фаза:** [P05](../phases/P05.md)

## Пошаговый сценарий

1. Загрузить одинаковый JPEG (`4000×3000`, с EXIF-поворотом) на сайт A и сайт B; убедиться в дедупликации `v_blobs` и разных `/media/p/{site}/{short_id}/...` URL (0 сырых SHA-256).
2. Изменить `focal_x/y` на сайте A: проверить, что `spec_hash` и URL изменились, старый кроп не перезаписан.
3. Отозвать ассет на сайте A (`RevokeAsset`): проверить `410 Gone` на сайте A (включая `If-None-Match` и откат к прошлому `Release`) и **`200 OK`** на сайте B.
4. Загрузить `protected` и `private` файлы; проверить `403/404` для гостя и `X-Accel-Redirect` (0 PHP-буферизации) для авторизованного `StaffUser`.
5. Прогнать `FiveStageGarbageCollector` для используемого и неиспользуемого ассета.
6. Имитировать PITR-откат и запустить `corex:media:replay-tombstones --epoch={N}` — убедиться, что отозванный ассет на A остался `410`.

## Отрицательные контроли

| Проверка | Вход | Ожидаемое наблюдение | Дефект |
|---|---|---|---|
| `SvgXxeBlocked` | SVG с `<!DOCTYPE`/`<!ENTITY` (`CVE-2026-107380`) | Отклонён **до** XML-парсинга | XXE дошёл до парсера |
| `SvgScriptSanitized` | SVG с `<script>`, `onclick`, `href="javascript:"` | Очищен `enshrined/svg-sanitize >= 1.1.1` + CSP sandbox | Исполняемый JS в SVG |
| `PixelBombRejected` | Изображение `50000×50000` | Pre-decode отказ (`> 50 MP`) | OOM воркера |
| `PolyglotRejected` | `shell.php.jpg` с PHP-заголовком | Отклонён по magic-bytes/декодеру | Сохранён полиглот |
| `FpmFfiDisabled` | Проверка `php-fpm` конфигурации | `ffi.enable` выключен (`false`/`preload`) | FFI включён в публичном FPM |
| `UsedAssetNotDeleted` | GC на ассете со ссылкой в `cms_med_placements` | `DeletionBlocker` блокирует удаление | Удалён живой файл |
| `AliasNotImmutable` | Заголовки `/files/{site}/{slug}.pdf` | Нет директивы `immutable` | Застревание старого файла на CDN |

## Пороги приёмки
- 0% PHP-FPM на `/media/p/`; 0 байт утечки при `404`/`410`; 100% изоляция сайтов при общем SHA-256.
