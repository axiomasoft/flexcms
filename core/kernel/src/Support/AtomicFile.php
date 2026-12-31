<?php

declare(strict_types=1);

namespace Flex\Kernel\Support;

use RuntimeException;

/**
 * Durable atomic file writer (temp file + fflush + fsync + chmod + rename)
 * with optional symlink rejection and OPcache invalidation.
 */
final class AtomicFile
{
    public static function write(
        string $path,
        string $contents,
        int $fileMode = 0644,
        int $dirMode = 0755,
        bool $invalidateOpcache = false,
        bool $rejectSymlinks = true,
    ): void {
        if ($rejectSymlinks && is_link($path)) {
            throw new RuntimeException("Refusing to write file through symlink '{$path}'.");
        }

        $directory = dirname($path);
        if ($rejectSymlinks && is_link($directory)) {
            throw new RuntimeException("Refusing to write file inside symlinked directory '{$directory}'.");
        }

        if (! is_dir($directory) && ! mkdir($directory, $dirMode, true) && ! is_dir($directory)) {
            throw new RuntimeException("Unable to create directory '{$directory}'.");
        }

        $pid = getmypid();
        $tmpPath = $path.'.'.($pid !== false ? $pid : 0).'.'.bin2hex(random_bytes(8)).'.tmp';
        $handle = fopen($tmpPath, 'wb');
        if ($handle === false) {
            throw new RuntimeException("Unable to open temporary file '{$tmpPath}'.");
        }

        $written = fwrite($handle, $contents);
        $flushed = fflush($handle);
        $synced = fsync($handle);
        $closed = fclose($handle);

        if ($written !== strlen($contents) || ! $flushed || ! $synced || ! $closed) {
            @unlink($tmpPath);
            throw new RuntimeException("Failed to durably write temporary file '{$tmpPath}'.");
        }

        @chmod($tmpPath, $fileMode);

        if (($rejectSymlinks && is_link($path)) || ! rename($tmpPath, $path)) {
            @unlink($tmpPath);
            throw new RuntimeException("Failed to atomically move temporary file to '{$path}'.");
        }

        $dirHandle = @fopen($directory, 'rb');
        if (is_resource($dirHandle)) {
            @fsync($dirHandle);
            fclose($dirHandle);
        }

        if ($invalidateOpcache && function_exists('opcache_invalidate')) {
            opcache_invalidate($path, true);
        }
    }

    public static function writePhpReturn(
        string $path,
        mixed $payload,
        int $fileMode = 0644,
        int $dirMode = 0755,
        bool $rejectSymlinks = true,
    ): void {
        $contents = "<?php\n\ndeclare(strict_types=1);\n\nreturn ".var_export($payload, true).";\n";

        self::write(
            path: $path,
            contents: $contents,
            fileMode: $fileMode,
            dirMode: $dirMode,
            invalidateOpcache: true,
            rejectSymlinks: $rejectSymlinks,
        );
    }

    public static function writeJson(
        string $path,
        mixed $payload,
        int $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        bool $trailingNewline = false,
        int $fileMode = 0644,
        int $dirMode = 0755,
        bool $rejectSymlinks = true,
    ): void {
        $encoded = json_encode($payload, $flags);
        if (! is_string($encoded)) {
            throw new RuntimeException("Failed to encode JSON payload for '{$path}'.");
        }

        if ($trailingNewline) {
            $encoded .= "\n";
        }

        self::write(
            path: $path,
            contents: $encoded,
            fileMode: $fileMode,
            dirMode: $dirMode,
            invalidateOpcache: false,
            rejectSymlinks: $rejectSymlinks,
        );
    }

    public static function remove(string $path, bool $invalidateOpcache = false): void
    {
        if (is_file($path) && ! is_link($path)) {
            @unlink($path);
        }

        if ($invalidateOpcache && function_exists('opcache_invalidate')) {
            opcache_invalidate($path, true);
        }
    }
}
