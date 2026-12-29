<?php

declare(strict_types=1);

namespace Chatom\Search\Internal;

use Chatom\Plugins\Contracts\DriverFactory;
use Chatom\Search\Internal\Drivers\DatabaseDriverFactory;
use Packman\Attributes\Internal;
use Packman\Extensions\Concerns\Composition\ContributesToSlots;
use Packman\Extensions\Contracts\Composition\WithSlots;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Data\Plugin\PluginManifest;
use Packman\Plugins\Laravel\PluginRegistrar;

/** The search driver; core registers it always. Its HTTP endpoint loads only through `chatom.route.endpoints`. */
#[Internal]
final class SearchPlugin implements ExtensionPlugin, WithSlots
{
    use ContributesToSlots;

    public const string ID = 'chatom.search';

    public function manifest(): PluginManifest
    {
        return new PluginManifest(id: self::ID, requires: ['chatom.core']);
    }

    public function register(PluginRegistrar $registrar): void {}

    /** @return list<array{slot: class-string, id: string, implementation: class-string, priority?: int, key?: string|null}> */
    public function slotContributions(): array
    {
        return [
            ['slot' => DriverFactory::class, 'id' => 'search.database', 'implementation' => DatabaseDriverFactory::class, 'key' => 'search.database'],
        ];
    }
}
