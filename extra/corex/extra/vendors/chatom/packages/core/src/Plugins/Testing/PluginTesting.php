<?php

declare(strict_types=1);

namespace Chatom\Plugins\Testing;

use Chatom\Configuration\Internal\Services\DefinitionsLoader;
use Chatom\Plugins\Contracts\GraphView;
use Chatom\Plugins\Internal\PluginGraphCompiler;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;

/** Uses the production compiler and cache without replacing their graph objects. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class PluginTesting
{
    /** @param list<class-string<ExtensionPlugin>> $plugins */
    public static function compile(array $plugins): GraphView
    {
        return (new PluginGraphCompiler)->compile($plugins);
    }

    public static function cachePath(): string
    {
        return resolve(DefinitionsLoader::class)->cache()->path();
    }

    public static function cached(): GraphView
    {
        return resolve(DefinitionsLoader::class)->load()->plugins;
    }
}
