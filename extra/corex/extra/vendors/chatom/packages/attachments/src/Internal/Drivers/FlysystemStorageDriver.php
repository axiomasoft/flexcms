<?php

declare(strict_types=1);

namespace Chatom\Attachments\Internal\Drivers;

use Carbon\CarbonImmutable;
use Chatom\Attachments\Internal\Settings\AttachmentSettings;
use Chatom\Messages\Enums\RejectionCode;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Storage\Contracts\AddressableStorageDriver;
use finfo;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Packman\Attributes\Internal;
use RuntimeException;

/**
 * Filesystem-backed StorageDriver over Laravel's Storage (Flysystem). Writes the
 * uploaded binary to the configured attachments disk. The persisted locator is
 * the disk-relative key (`chatom/…`) passed to {@see storeAt()}, or the public
 * url returned by {@see store()}; {@see delete()}/{@see temporaryUrl()} accept
 * either. A key is used as is; a url is accepted only when it round-trips, i.e.
 * the key taken from its `chatom/…` path suffix yields that same url on this
 * disk. The disk's base url is never probed with an empty key, which S3 disks
 * without a configured `url` reject.
 *
 * The disk is config-driven (chatom.attachments.disk), so the same code targets
 * local, S3, or any Flysystem adapter — the application decides where bytes live.
 * temporaryUrl() degrades to the plain url on disks that cannot sign one (e.g.
 * the local driver), so callers always get an addressable string.
 */
#[Internal]
final readonly class FlysystemStorageDriver implements AddressableStorageDriver
{
    /** @var list<string> */
    private const array SAFE_INLINE_IMAGE_MIMES = [
        'image/png',
        'image/jpeg',
        'image/gif',
        'image/webp',
        'image/avif',
    ];

    public function __construct(private AttachmentSettings $settings) {}

    public function store(UploadedFile $file, string $path): string
    {
        $key = trim($path, '/').'/'.$this->fileName();
        $this->storeAt($file, $key);

        return $this->locator($key);
    }

    public function locator(string $key): string
    {
        return $this->disk()->url($key);
    }

    public function storeAt(UploadedFile $file, string $key): void
    {
        $stored = $this->disk()->putFileAs(dirname($key), $file, basename($key), $this->storageOptions($file));

        if (in_array($stored, [false, '', '0'], true)) {
            throw new RuntimeException('Unable to persist the attachment blob.');
        }
    }

    /**
     * Pass `ContentDisposition => attachment` for non-raster-image uploads so object stores
     * force download rather than inline browser execution.
     *
     * @return array<string, mixed>
     */
    private function storageOptions(UploadedFile $file): array
    {
        $path = $file->getRealPath();
        $mime = is_string($path) && $path !== '' ? new finfo(FILEINFO_MIME_TYPE)->file($path) : false;

        if (is_string($mime) && in_array(strtolower($mime), self::SAFE_INLINE_IMAGE_MIMES, true)) {
            return [];
        }

        return ['ContentDisposition' => 'attachment'];
    }

    public function delete(string $url): bool
    {
        $path = $this->pathFromLocator($url);

        return $path !== null && $this->disk()->delete($path);
    }

    public function temporaryUrl(string $url, int $ttlSeconds = 3600): string
    {
        $disk = $this->disk();
        $path = $this->pathFromLocator($url);

        if ($path === null) {
            throw new MessageRejectedException(reason: RejectionCode::AttachmentLocatorInvalid);
        }

        if (! $disk->providesTemporaryUrls()) {
            return $disk->url($path);
        }

        return $disk->temporaryUrl(
            $path,
            CarbonImmutable::now()->addSeconds($ttlSeconds),
        );
    }

    private function disk(): FilesystemAdapter
    {
        return Storage::disk($this->settings->disk);
    }

    /**
     * Use an opaque collision-resistant filename. The client-supplied name is
     * persisted separately as Attachment.name and never enters the stored path.
     */
    private function fileName(): string
    {
        return (string) Str::uuid();
    }

    /**
     * Resolve a persisted locator to a disk-relative key. A `chatom/…` locator is
     * the key itself; anything else must be a url this disk produces for a key.
     */
    private function pathFromLocator(string $locator): ?string
    {
        if (str_starts_with($locator, 'chatom/')) {
            return $this->safeKey($locator);
        }

        if (preg_match('/[\\\\\x00-\x1f\x7f]/', $locator) === 1) {
            return null;
        }

        $path = parse_url($locator, PHP_URL_PATH);
        $scheme = parse_url($locator, PHP_URL_SCHEME);

        if (! is_string($path) || ($scheme !== null && ! in_array(strtolower((string) $scheme), ['http', 'https'], true))) {
            return null;
        }

        $path = rawurldecode($path);

        if (str_contains($path, '..') || preg_match('/[%\\\\\x00-\x1f\x7f]/', $path) === 1) {
            return null;
        }
        $matches = [];
        $offset = 0;
        while (($offset = strpos($path, '/chatom/', $offset)) !== false) {
            $key = $this->safeKey(substr($path, ++$offset));

            if ($key === null) {
                continue;
            }

            try {
                if ($this->disk()->url($key) === $locator) {
                    $matches[$key] = true;
                }
            } catch (RuntimeException|InvalidArgumentException) {
                // This suffix may belong to the URL base rather than a disk key.
            }
        }

        return count($matches) === 1 ? array_key_first($matches) : null;
    }

    private function safeKey(string $path): ?string
    {
        if (str_contains($path, '..') || str_contains($path, '\\') || str_contains($path, '%') || preg_match('/[\x00-\x1f\x7f]/', $path) === 1
            || str_starts_with($path, '/') || ! str_starts_with($path, 'chatom/')) {
            return null;
        }

        if (array_any(explode('/', $path), static fn (string $part): bool => $part === '' || $part === '.')) {
            return null;
        }

        return $path;
    }
}
