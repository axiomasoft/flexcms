<?php

declare(strict_types=1);

namespace Vaulter\Media\ValueObjects\Attachments;

use ArrayObject;
use Illuminate\Http\UploadedFile;
use InvalidArgumentException;
use Packman\Attributes\Api;
use Packman\Attributes\Internal;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use Throwable;

/**
 * Typed binary source for attaching new media into Vaulter CAS without depending on `vaulter-drive`.
 */
#[Api(since: '1.0')]
final readonly class MediaInput
{
    /** @var ArrayObject<int, resource> */
    private ArrayObject $ownedHandles;

    /** @param string|resource|StreamInterface $source */
    private function __construct(
        private mixed $source,
        private string $kind,
        private string $filename,
        private ?string $declaredMimeType,
        private ?int $declaredSize,
    ) {
        if (trim($filename) === '' || str_contains($filename, "\0")) {
            throw new InvalidArgumentException('A media filename is required.');
        }

        if ($declaredSize !== null && $declaredSize < 0) {
            throw new InvalidArgumentException('Declared media size cannot be negative.');
        }

        $this->ownedHandles = self::newOwnedHandles();
    }

    /** @return ArrayObject<int, resource> */
    private static function newOwnedHandles(): ArrayObject
    {
        return new ArrayObject;
    }

    public static function fromUploadedFile(UploadedFile $file, ?string $name = null): self
    {
        $size = $file->getSize();

        return new self(
            source: $file->getPathname(),
            kind: 'path',
            filename: $name ?? $file->getClientOriginalName(),
            declaredMimeType: $file->getClientMimeType(),
            declaredSize: is_int($size) ? $size : null,
        );
    }

    public static function fromPath(string $path, ?string $name = null, ?string $declaredMimeType = null): self
    {
        if ($path === '' || str_contains($path, "\0")) {
            throw new InvalidArgumentException('A readable file path is required.');
        }

        return new self(
            source: $path,
            kind: 'path',
            filename: $name ?? basename($path),
            declaredMimeType: $declaredMimeType,
            declaredSize: null,
        );
    }

    /** @param resource $stream Read from current position; caller retains stream ownership. */
    public static function fromStream(mixed $stream, string $name, ?string $declaredMimeType = null, ?int $declaredSize = null): self
    {
        if (!is_resource($stream) || get_resource_type($stream) !== 'stream') {
            throw new InvalidArgumentException('An open readable stream resource is required.');
        }

        $mode = stream_get_meta_data($stream)['mode'];
        if (!str_contains($mode, 'r') && !str_contains($mode, '+')) {
            throw new InvalidArgumentException('An open readable stream resource is required.');
        }

        return new self(
            source: $stream,
            kind: 'stream',
            filename: $name,
            declaredMimeType: $declaredMimeType,
            declaredSize: $declaredSize,
        );
    }

    public static function fromString(string $bytes, string $name, ?string $declaredMimeType = null): self
    {
        return new self(
            source: $bytes,
            kind: 'string',
            filename: $name,
            declaredMimeType: $declaredMimeType,
            declaredSize: strlen($bytes),
        );
    }

    public static function fromPsrStream(StreamInterface $stream, string $name, ?string $declaredMimeType = null): self
    {
        if (!$stream->isReadable()) {
            throw new InvalidArgumentException('A readable PSR stream is required.');
        }

        return new self(
            source: $stream,
            kind: 'psr',
            filename: $name,
            declaredMimeType: $declaredMimeType,
            declaredSize: $stream->getSize(),
        );
    }

    public function filename(): string
    {
        return $this->filename;
    }

    public function declaredMimeType(): ?string
    {
        return $this->declaredMimeType;
    }

    public function declaredSize(): ?int
    {
        return $this->declaredSize;
    }

    /**
     * Open a PHP stream resource for CAS staging. Call {@see releaseIfOwned()} in a finally block.
     *
     * @return resource
     */
    #[Internal]
    public function openStream(): mixed
    {
        if ($this->kind === 'stream') {
            if (!is_resource($this->source)) {
                throw new RuntimeException('Media stream is no longer open.');
            }

            return $this->source;
        }

        if ($this->kind === 'psr') {
            if (!$this->source instanceof StreamInterface) {
                throw new RuntimeException('Invalid PSR media stream.');
            }

            return $this->copyToTempHandle(function (mixed $handle): void {
                while (!$this->source->eof()) {
                    $chunk = $this->source->read(65536);
                    if ($chunk === '') {
                        break;
                    }
                    $this->writeAll($handle, $chunk);
                }
            });
        }

        if (!is_string($this->source)) {
            throw new RuntimeException('Invalid media source.');
        }

        if ($this->kind === 'string') {
            $bytes = $this->source;

            return $this->copyToTempHandle(function (mixed $handle) use ($bytes): void {
                $this->writeAll($handle, $bytes);
            });
        }

        try {
            $handle = @fopen($this->source, 'rb');
        } catch (Throwable) {
            throw new RuntimeException('Unable to open media source.');
        }

        if ($handle === false) {
            throw new RuntimeException('Unable to open media source.');
        }

        $this->ownedHandles[(int) $handle] = $handle;

        return $handle;
    }

    /** @param resource $handle */
    #[Internal]
    public function releaseIfOwned(mixed $handle): void
    {
        $id = (int) $handle;
        if (!isset($this->ownedHandles[$id])) {
            return;
        }

        $owned = $this->ownedHandles[$id];
        unset($this->ownedHandles[$id]);

        if (is_resource($owned)) {
            fclose($owned);
        }
    }

    /**
     * @param  callable(resource): void $writer
     * @return resource
     */
    private function copyToTempHandle(callable $writer): mixed
    {
        $handle = fopen('php://temp', 'w+b');
        if ($handle === false) {
            throw new RuntimeException('Unable to open temporary media buffer.');
        }

        $this->ownedHandles[(int) $handle] = $handle;

        try {
            $writer($handle);
            rewind($handle);

            return $handle;
        } catch (Throwable $exception) {
            $this->releaseIfOwned($handle);

            throw $exception;
        }
    }

    /** @param resource $handle */
    private function writeAll(mixed $handle, string $bytes): void
    {
        $offset = 0;
        $length = strlen($bytes);
        while ($offset < $length) {
            $written = fwrite($handle, substr($bytes, $offset, 65536));
            if ($written === false || $written === 0) {
                throw new RuntimeException('Unable to buffer media bytes.');
            }
            $offset += $written;
        }
    }
}
