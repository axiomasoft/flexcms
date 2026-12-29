<?php

declare(strict_types=1);

namespace Chatom\Testkit\Internal\Contracts;

use Chatom\ChatomServiceProvider;
use Chatom\Plugins\Contracts\GraphView;
use Illuminate\Contracts\Container\BindingResolutionException;
use Packman\Attributes\Internal;
use ReflectionClass;
use RuntimeException;

/** On-disk contracts are resolved through the resource root their owning plugin declares. */
#[Internal]
final class ContractFiles
{
    public static function directory(string $owner = 'core'): string
    {
        if ($owner === 'core') {
            return dirname((string) new ReflectionClass(ChatomServiceProvider::class)->getFileName(), 2).'/resources/contracts';
        }
        $root = resolve(GraphView::class)->resourceRoot($owner)
            ?? throw new RuntimeException('Unknown contract owner: '.$owner);

        return $root.'/contracts';
    }

    /**
     * The contract directories of core and of every enabled plugin that ships resources.
     *
     * @return list<string>
     */
    public static function directories(): array
    {
        $directories = [self::directory()];

        try {
            $roots = resolve(GraphView::class)->resourceRoots;
        } catch (BindingResolutionException) {
            $roots = []; // no application: core contracts only
        }

        foreach ($roots as $root) {
            if ($root !== null && is_dir($root.'/contracts')) {
                $directories[] = $root.'/contracts';
            }
        }

        return $directories;
    }

    public static function schema(string $name, string $owner = 'core'): string
    {
        return self::directory($owner).'/json-schema/'.$name.'.json';
    }

    public static function openApi(string $owner = 'core'): string
    {
        return self::directory($owner).'/openapi.json';
    }
}
