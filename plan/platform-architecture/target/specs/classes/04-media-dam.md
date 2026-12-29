# Классы 04: Media/DAM (`Vaulter` → `core/media` → `packages/media`)

> Связанные спецификации: [03-media-dam.md](../ddl/03-media-dam.md), [K06](../contracts/K06-media-dam-delivery-and-svg-security.md), [UR-03](../upstream-requests/UR-03-vaulter.md). Фаза: [P05](../../phases/P05.md).

## 1. Переиспользуемые классы `extra/vendors/vaulter/packages/media` (read-only)

| Класс `Vaulter\Media\` | Назначение (НЕ дублировать!) |
|---|---|
| `Cas\BlobStore` (`Contracts\Cas\BlobStore`) | `commit()`, `commitStaged()`, `read()` — CAS-дедупликация |
| `Cas\BlobPins` (`Contracts\Cas\BlobPins`) | `pin()`, `unpin()`, `releaseOwner()` внутри `VaulterDatabase::transaction()` |
| `Cas\BlobGarbageCollector` | 2-фазный `SERIALIZABLE` GC с retry `40001` |
| `Cas\BlobReconciler` / `Cas\BlobScrubber` | Сверка сирот и стриминговая проверка SHA-256 |
| `Content\ClamAvContentScanner` | `zINSTREAM`, `MIN_VERSION = '1.5.5'` (явный DI-бинд из-за бага [UR-03](../upstream-requests/UR-03-vaulter.md)) |
| `Contracts\Cas\DirectContentUrlSigner` | SPI подписанных URL (реализуется в `packages/media`) |
| `ValueObjects\Cas\BlobScope` | `DedupScope::Tenant \| Drive \| Off` |

## 2. Расширение `core/media` (`CoreX\Media\`, 49 → ~70 ф.)

| Класс (`CoreX\Media\`) | Ключевые методы | Ответственность |
|---|---|---|
| `Contracts\AssetManager` | `upload()`, `move()`, `tag()`, `setFocalPoint()`, `setVisibility()`, `delete()`, `restore()` | Высокоуровневый DAM API поверх `MediaLibrary` + `Vaulter` |
| `Contracts\AssetUsageProvider` | `usagesOf(ExecutionContext $ctx, string $fileId): iterable` | Реализуется потребителями (`packages/media`, `products/store`) |
| `Contracts\DeletionBlocker` | `blockingReasons(ExecutionContext $ctx, string $fileId): array` | Блокирует удаление используемого ассета |
| `Contracts\ImageProcessor` | `probe()`, `transform(Stream, TransformSpec): TransformedAsset` | Pre-decode лимиты `≤ 50 MP` (`20–25 MP` на 2 ГБ VPS), `≤ 12 000 px`, `≤ 5 каналов`, EXIF-автоповорот ДО стриппинга EXIF, сохранение sRGB ICC |
| `Processing\VipsDriver` | CLI / изолированный воркер очереди | **`ffi.enable=true` в `php-fpm` ЗАПРЕЩЁН** |
| `Processing\GdDriver` | Fallback для малых инсталляций | Безопасный дефолт |
| `Processing\ImgproxyDriver` | Signed URL к внешнему `imgproxy` | Асинхронный AVIF/WebP |
| `Security\SvgSanitizer` | `sanitize(string $rawSvg): string` | 5 слоёв: право `media.upload_svg` → запрет ImageMagick → reject `<!DOCTYPE`/`<!ENTITY` до XML-парсинга → `enshrined/svg-sanitize >= 1.1.1` → CSP |
| `Revocation\RevokeAsset` | `revoke(ExecutionContext $ctx, string $fileId, string $reason): TombstoneReceipt` | Пишет `med_tombstones` с `(scope_id, restore_epoch)` — сайт B с тем же SHA-256 не затронут |
| `Revocation\TombstoneReplayer` | `replayForEpoch(string $epoch): ReplayReport` | CLI `corex:media:replay-tombstones --epoch={N}` (подключена к `packages/system/Recovery`) |
| `Gc\FiveStageGarbageCollector` | `run(int $graceHours, bool $dryRun): GcReport` | 5 этапов: soft-delete → pre-check (`AssetUsageProvider` + `DeletionBlocker`) → `unpin` → `BlobGarbageCollector::collect()` → аудит |

## 3. Новый пакет `packages/media` (`FlexCMS\Media\`)

| Класс | Ответственность |
|---|---|
| `MediaModule`, `MediaServiceProvider` | `WithSchema` (`cms_med_*`), `WithPermissions`, `WithPanels`, `WithRoutes` |
| `Delivery\MediaUrlBuilder` | `/media/p/{site}/{short_id}/v{ver}-{spec_hash}/{slug}-{w}w.{ext}` (0 сырых SHA-256; `focal_x/y` входит в `spec_hash`) |
| `Delivery\MediaController` | `/media/s/` (`protected`) и `/media/x/` (`private`) → проверка `AzGuard` + `med_tombstones` → `X-Accel-Redirect` (0 буферизации в PHP); `/files/*` без `immutable` |
| `Delivery\HostSignedUrlSigner` | Реализация `Vaulter\Media\Contracts\Cas\DirectContentUrlSigner` |
| `Delivery\CdnPurgeAdapter` | Интерфейс + адаптеры инвалидации при `AssetRevoked` |
| `Usage\CmsPlacementUsageProvider` | Реализует `AssetUsageProvider` по `cms_med_placements` |
| `View\ImageComponent` | Blade `<x-fx-image>` (srcset, width/height, lazy/eager, `focal_x/y` `object-position`) |
| `Filament\MediaLibraryPage`, `Filament\MediaPicker` | Сервисный контракт + DTO в `P05`; полная 3-панельная полировка и `JsComponent` в `P09` |

## 4. Полная ликвидация `packages/media-publication` (33 ф.) и 3 медиа-файлов `app/Publication/`

| Удаляемый файл / группа | Замена в v2 |
|---|---|
| `AllowPublication`, `PrepareGrant`, `PreparedGrant`, `ConfirmGrantUses`, `GrantRef`, `ReadGrantedImage`, `ReleaseGrantPin`, `RevokeGrant`, `RestrictionJournal`, `Retention` | `AssetManager`, `cms_med_placements`, `RevokeAsset`, `med_tombstones`, `FiveStageGarbageCollector` |
| `SourceLibrary`, `StoreSource`, `PrepareSourceUse`, `SiteMediaPolicy`, `MediaRoutes`, `MediaFilamentPlugin` | `core/media` + `packages/media` |
| `app/Publication/{ActiveImageUses,PreparePageImages,media-restrictions}.php` | `CmsPlacementUsageProvider`, событие `ReleasePublished`, `corex:media:replay-tombstones` |
