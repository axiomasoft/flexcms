<?php

declare(strict_types=1);

namespace Chatom\Http\Internal\Contract;

use Chatom\Plugins\Internal\PluginContributions;
use Illuminate\Contracts\Container\BindingResolutionException;
use Packman\Attributes\Internal;
use RuntimeException;

/** On-disk contracts are resolved through the resource root their owning plugin declares. */
#[Internal]
final class ContractFiles
{
    public static function directory(string $owner = 'core'): string
    {
        if ($owner === 'core') {
            return dirname(__DIR__, 4).'/resources/contracts';
        }
        $root = resolve(PluginContributions::class)->graph()->resourceRoot($owner)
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
            $roots = resolve(PluginContributions::class)->graph()->resourceRoots;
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
