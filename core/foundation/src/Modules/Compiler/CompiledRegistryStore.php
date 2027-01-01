<?php

declare(strict_types=1);

namespace Flex\Foundation\Modules\Compiler;

use Closure;
use Flex\Foundation\Modules\Data\CompiledModules;
use Flex\Foundation\Modules\Exceptions\ModuleCompilationException;
use Flex\Kernel\Support\AtomicFile;
use RuntimeException;

/**
 * Persists and reads the compiled module registry atomically (tmp + fsync + rename)
 * at bootstrap/cache/flex-modules.php, strictly enforcing zero Closures or objects.
 */
final class CompiledRegistryStore
{
    private ?CompiledModules $snapshot = null;

    /** @var array{int, int, int, int, int}|null */
    private ?array $identity = null;

    public function __construct(
        private readonly string $path,
        private bool $rebuilding = false,
    ) {}

    public function path(): string
    {
        return $this->path;
    }

    public function exists(): bool
    {
        return $this->fileIdentity() !== null;
    }

    /** @return array{int, int, int, int, int}|null */
    private function fileIdentity(): ?array
    {
        if ($this->rebuilding) {
            return null;
        }
        clearstatcache(true, $this->path);
        if (! is_file($this->path) || is_link($this->path)) {
            return null;
        }

        // Writers always publish by rename. An inode change detects two builds
        // in the same second even when the file size and timestamps match.
        $file = stat($this->path);

        return $file === false ? null : [$file['dev'], $file['ino'], $file['mtime'], $file['ctime'], $file['size']];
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

        AtomicFile::writePhpReturn(
            path: $this->path,
            payload: $payload,
            fileMode: 0644,
            dirMode: 0755,
            rejectSymlinks: true,
        );
        $this->rebuilding = false;
        $this->snapshot = null;
    }

    public function load(): CompiledModules
    {
        $identity = $this->fileIdentity();
        if ($identity === null) {
            $this->snapshot = null;
            throw new RuntimeException("Compiled module registry not found at '{$this->path}'.");
        }

        if ($this->snapshot instanceof CompiledModules && $this->identity === $identity) {
            return $this->snapshot;
        }

        $data = require $this->path;
        if (! is_array($data)) {
            throw new RuntimeException("Compiled module registry at '{$this->path}' must return an array.");
        }

        self::assertScalarSafe($data);
        /** @var array<string, mixed> $data */
        $compiled = CompiledModules::fromArray($data);
        $this->identity = $identity;
        $this->snapshot = $compiled;

        return $compiled;
    }

    public function clear(): void
    {
        AtomicFile::remove($this->path, invalidateOpcache: true);
        $this->snapshot = null;
        $this->rebuilding = false;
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
