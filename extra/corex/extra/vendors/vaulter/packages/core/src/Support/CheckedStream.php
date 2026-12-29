<?php

declare(strict_types=1);

namespace Vaulter\Support;

use Packman\Attributes\Api;
use Vaulter\Exceptions\Io\StreamFlushException;

/**
 * Explicit fail-closed stream flush/close, file write, and file copy helpers.
 */
#[Api(since: '1.0')]
final class CheckedStream
{
    /**
     * Flush buffered writes and close a writable stream, failing loudly if either fails.
     */
    public static function closeWrite(mixed $stream, string $context): void
    {
        if (!is_resource($stream)) {
            throw StreamFlushException::forWrite($context);
        }

        $flushed = fflush($stream);
        $closed = fclose($stream);

        if ($flushed === false || $closed === false) {
            throw StreamFlushException::forWrite($context);
        }
    }

    /**
     * Write an entire string to $path and throw if the write failed or truncated.
     */
    public static function writeFile(string $path, string $contents, int $flags = 0): int
    {
        $written = file_put_contents($path, $contents, $flags);

        if ($written === false || $written !== strlen($contents)) {
            throw StreamFlushException::forWrite($path);
        }

        return $written;
    }

    /**
     * Copy $from to $to and throw if the copy failed.
     */
    public static function copyFile(string $from, string $to): void
    {
        if (!copy($from, $to)) {
            throw StreamFlushException::forWrite($to);
        }
    }
}
