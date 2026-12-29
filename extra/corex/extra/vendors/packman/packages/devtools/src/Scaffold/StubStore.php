<?php

declare(strict_types=1);

namespace Packman\DevTools\Scaffold;

use InvalidArgumentException;
use Packman\Attributes\Api;
use RuntimeException;

/**
 * Loads scaffolding stubs, renders placeholders strictly (failing on unresolved tokens), and sorts imports.
 */
#[Api(since: '1.0')]
final readonly class StubStore
{
    /** @var non-empty-list<string> */
    private array $roots;

    /** @param  list<string>  $fallbackRoots */
    public function __construct(string $stubsRoot, array $fallbackRoots = [])
    {
        $roots = [$stubsRoot, ...$fallbackRoots];
        $normalized = [];

        foreach ($roots as $root) {
            if ($root !== '') {
                $normalized[] = $root;
            }
        }

        if ($normalized === []) {
            throw new InvalidArgumentException('StubStore requires at least one non-empty stub root directory.');
        }

        $this->roots = $normalized;
    }

    /** Creates a layered StubStore where earlier roots take precedence over later fallback roots. */
    public static function layered(string ...$roots): self
    {
        $filtered = array_values(array_filter($roots, static fn (string $root): bool => $root !== ''));

        if ($filtered === []) {
            throw new InvalidArgumentException('StubStore::layered() requires at least one non-empty stub root directory.');
        }

        $primary = array_shift($filtered);

        return new self($primary, $filtered);
    }

    public static function defaultRoot(): string
    {
        return dirname(__DIR__, 2).'/stubs';
    }

    public function exists(string $stubRelativePath): bool
    {
        return $this->resolveStubPath($stubRelativePath) !== null;
    }

    /** @param array<string, string> $variables */
    public function render(string $stubRelativePath, array $variables): string
    {
        $resolved = $this->resolveStubPath($stubRelativePath);

        if ($resolved === null) {
            $firstPath = rtrim($this->roots[0], '/').'/'.ltrim(str_replace('\\', '/', $stubRelativePath), '/');

            throw new RuntimeException("Scaffold stub not found: {$firstPath}");
        }

        $template = file_get_contents($resolved);

        if (! is_string($template)) {
            throw new RuntimeException("Unable to read scaffold stub: {$resolved}");
        }

        $rendered = $template;
        foreach ($variables as $key => $value) {
            $rendered = str_replace('{{ '.$key.' }}', $value, $rendered);
            $rendered = str_replace('{{'.$key.'}}', $value, $rendered);
        }

        if (preg_match('/\{\{\s*[a-zA-Z0-9_]+\s*\}\}/', $rendered, $matches) === 1) {
            throw new RuntimeException(sprintf(
                'Unresolved placeholder %s in rendered stub [%s].',
                $matches[0],
                $stubRelativePath,
            ));
        }

        return $rendered;
    }

    private function resolveStubPath(string $stubRelativePath): ?string
    {
        $relative = str_replace('\\', '/', $stubRelativePath);

        if (
            $relative === ''
            || str_contains($relative, "\0")
            || str_starts_with($relative, '/')
            || str_contains('/'.$relative.'/', '/../')
        ) {
            throw new RuntimeException('Scaffold stub path must stay inside the stub root.');
        }

        foreach ($this->roots as $layerRoot) {
            $root = realpath($layerRoot);

            if ($root === false) {
                continue;
            }

            $fullPath = rtrim($layerRoot, '/').'/'.$relative;
            $resolved = realpath($fullPath);

            if ($resolved === false) {
                continue;
            }

            if (! str_starts_with($resolved, rtrim($root, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR)) {
                throw new RuntimeException('Scaffold stub path must stay inside the stub root.');
            }

            if (is_file($resolved)) {
                return $resolved;
            }
        }

        return null;
    }

    /** @param list<string> $classes */
    public static function imports(array $classes): string
    {
        $unique = array_values(array_unique(array_filter(
            array_map(static fn (string $class): string => ltrim(trim($class), '\\'), $classes),
            static fn (string $class): bool => $class !== '',
        )));
        usort($unique, static fn (string $a, string $b): int => strcasecmp(str_replace('\\', ' ', $a), str_replace('\\', ' ', $b)));

        return implode("\n", array_map(
            static fn (string $class): string => "use {$class};",
            $unique,
        ));
    }
}
