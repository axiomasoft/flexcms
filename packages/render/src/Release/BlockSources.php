<?php

declare(strict_types=1);

namespace Flex\Render\Release;

use Flex\Foundation\Modules\Data\ModuleDescriptor;
use Flex\Render\Data\BlockPackageSource;
use Packman\Modules\Contracts\Definition\ModuleDefinition;
use ReflectionClass;

/** Every directory a block release is built from: module packages, themes and per-site studio overrides. */
final readonly class BlockSources
{
    /**
     * @param  list<BlockPackageSource>  $packages
     * @param  list<string>  $themes
     * @param  array<string, string>  $studio  site id => directory
     */
    public function __construct(
        public array $packages,
        public array $themes,
        public array $studio,
    ) {}

    /**
     * @param  list<ModuleDescriptor>  $modules
     * @param  list<string>  $themes  directories below `$themesPath`
     */
    public static function discover(array $modules, string $studioPath, string $themesPath, array $themes): self
    {
        $packages = [];
        foreach ($modules as $module) {
            $source = self::package($module);
            if ($source instanceof BlockPackageSource) {
                $packages[] = $source;
            }
        }

        usort($packages, static fn (BlockPackageSource $a, BlockPackageSource $b): int => $a->manifest->composerName <=> $b->manifest->composerName);

        $studio = [];
        $directories = glob($studioPath.'/*', GLOB_ONLYDIR);
        foreach ($directories === false ? [] : $directories as $directory) {
            $studio[basename($directory)] = $directory;
        }
        ksort($studio, SORT_STRING);

        return new self($packages, array_map(static fn (string $theme): string => $themesPath.'/'.$theme, $themes), $studio);
    }

    /** @return list<string> */
    public function roots(): array
    {
        return [
            ...array_map(static fn (BlockPackageSource $source): string => $source->root, $this->packages),
            ...$this->themes,
            ...array_values($this->studio),
        ];
    }

    /** The package root and namespace follow from where a declared component lives: `<root>/blocks/<Name>/Definition.php`. */
    private static function package(ModuleDescriptor $module): ?BlockPackageSource
    {
        if (! is_subclass_of($module->class, ModuleDefinition::class)) {
            return null;
        }
        $manifest = (new $module->class)->manifest();
        $component = $manifest->components[0] ?? null;
        if (! is_string($component) || ! class_exists($component)) {
            return null;
        }

        $suffix = '/blocks/'.implode('/', array_slice(explode('\\', $component), -2)).'.php';
        $file = str_replace('\\', '/', (string) (new ReflectionClass($component))->getFileName());
        if (! str_ends_with($file, $suffix)) {
            return null;
        }

        return new BlockPackageSource(
            manifest: $manifest,
            root: substr($file, 0, -strlen($suffix)),
            namespacePrefix: implode('\\', array_slice(explode('\\', $component), 0, -2)).'\\',
        );
    }
}
