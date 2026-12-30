<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Modules\Compiler;

use Closure;
use FlexCMS\Foundation\Modules\Data\CompiledModules;
use FlexCMS\Foundation\Modules\Exceptions\ModuleCompilationException;
use RuntimeException;

/**
 * Persists and reads the compiled module registry atomically (tmp + fsync + rename)
 * at bootstrap/cache/flex-modules.php, strictly enforcing zero Closures or objects.
 */
final readonly class CompiledRegistryStore
{
    public function __construct(
        private string $path,
    ) {}

    public function path(): string
    {
        return $this->path;
    }

    public function exists(): bool
    {
        clearstatcache(true, $this->path);

        return ! is_link($this->path) && is_file($this->path);
    }

    public function write(CompiledModules $compiled): void
    {
        if ($compiled->containsClosures) {
            throw new ModuleCompilationException(
                ModuleCompilationException::CLOSURE_IN_MANIFEST,
                'Compiled registry must not declare containsClosures = true.',
            );
        }

        if (is_link($this->path)) {
            throw new RuntimeException("Refusing to write compiled module registry through symlink '{$this->path}'.");
        }

        $payload = $compiled->toArray();
        self::assertScalarSafe($payload);

        $directory = dirname($this->path);
        if (is_link($directory)) {
            throw new RuntimeException("Refusing to write compiled module registry inside symlinked directory '{$directory}'.");
        }
        if (! is_dir($directory) && ! mkdir($directory, 0755, true) && ! is_dir($directory)) {
            throw new RuntimeException("Unable to create cache directory '{$directory}'.");
        }

        $tmpPath = $this->path.'.'.bin2hex(random_bytes(8)).'.tmp';
        $contents = "<?php\n\ndeclare(strict_types=1);\n\nreturn ".var_export($payload, true).";\n";

        $handle = fopen($tmpPath, 'wb');
        if ($handle === false) {
            throw new RuntimeException("Unable to open temporary manifest file '{$tmpPath}'.");
        }

        $written = fwrite($handle, $contents);
        $flushed = fflush($handle);
        $synced = fsync($handle);
        fclose($handle);

        if ($written !== strlen($contents) || ! $flushed || ! $synced) {
            @unlink($tmpPath);
            throw new RuntimeException("Failed to durably write temporary manifest file '{$tmpPath}'.");
        }

        @chmod($tmpPath, 0644);

        if (is_link($this->path) || ! rename($tmpPath, $this->path)) {
            @unlink($tmpPath);
            throw new RuntimeException("Failed to atomically move compiled manifest to '{$this->path}'.");
        }

        if (function_exists('opcache_invalidate')) {
            opcache_invalidate($this->path, true);
        }
    }

    public function load(): CompiledModules
    {
        if (! $this->exists()) {
            throw new RuntimeException("Compiled module registry not found at '{$this->path}'.");
        }

        $data = require $this->path;
        if (! is_array($data)) {
            throw new RuntimeException("Compiled module registry at '{$this->path}' must return an array.");
        }

        self::assertScalarSafe($data);
        /** @var array<string, mixed> $data */

        return CompiledModules::fromArray($data);
    }

    public function clear(): void
    {
        if (is_file($this->path) && ! is_link($this->path)) {
            unlink($this->path);
        }
        if (function_exists('opcache_invalidate')) {
            opcache_invalidate($this->path, true);
        }
    }

    public static function assertScalarSafe(mixed $value, string $path = 'manifest'): void
    {
        if ($value === null || is_bool($value) || is_int($value) || is_string($value)) {
            return;
        }

        if (is_float($value)) {
            if (! is_finite($value)) {
                throw new ModuleCompilationException(
                    ModuleCompilationException::CLOSURE_IN_MANIFEST,
                    "Manifest path '{$path}' contains a non-finite float.",
                    ['path' => $path],
                );
            }

            return;
        }

        if (is_array($value)) {
            foreach ($value as $key => $item) {
                self::assertScalarSafe($item, $path.'.'.$key);
            }

            return;
        }

        if ($value instanceof Closure) {
            throw new ModuleCompilationException(
                ModuleCompilationException::CLOSURE_IN_MANIFEST,
                "Closure detected in compiled manifest at '{$path}'.",
                ['path' => $path, 'type' => Closure::class],
            );
        }

        throw new ModuleCompilationException(
            ModuleCompilationException::CLOSURE_IN_MANIFEST,
            "Non-scalar value of type '".get_debug_type($value)."' detected in compiled manifest at '{$path}'.",
            ['path' => $path, 'type' => get_debug_type($value)],
        );
    }
}
