<?php

declare(strict_types=1);

namespace Chatom\Plugins;

use Chatom\Plugins\Exceptions\InvalidPluginException;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Identity of a plugin and where its resources live. Versions are not declared here: Composer is the version
 * authority. A plugin never names another plugin: what it needs from a sibling it asks as a capability.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class PluginManifest
{
    public const string ID_PATTERN = '/^[a-z0-9]+(?:-[a-z0-9]+)*(?:\.[a-z0-9]+(?:-[a-z0-9]+)*)+$/';

    /** @var list<string> */
    public const array DATABASES = ['pgsql', 'mysql', 'sqlite'];

    /**
     * @param  string  $id  e.g. 'chatom.voice-message', 'acme.badge'
     * @param  ?string  $resourceRoot  absolute `resources` directory of the plugin (contracts live in `contracts/`),
     *                                 e.g. `dirname(__DIR__).'/resources'`; null = the plugin ships no resources
     * @param  list<string>  $databases  'pgsql', 'mysql', 'sqlite'; empty = every supported driver
     *
     * @throws InvalidPluginException
     */
    public function __construct(
        public string $id,
        public ?string $resourceRoot = null,
        public array $databases = [],
    ) {
        $problems = [];

        if (preg_match(self::ID_PATTERN, $id) !== 1) {
            $problems[] = "PLUGIN_INVALID_ID [{$id}] must be dot-separated lowercase kebab-case segments, e.g. 'acme.badge'";
        }

        if ($resourceRoot !== null && (preg_match('#^(?:/|[A-Za-z]:[\\\\/])#', $resourceRoot) !== 1 || in_array('..', $this->segments($resourceRoot), true))) {
            $problems[] = "PLUGIN_INVALID_RESOURCE_ROOT [{$id}] resourceRoot must be an absolute path without '..' segments";
        }

        foreach ($databases as $database) {
            if (! in_array($database, self::DATABASES, true)) {
                $problems[] = "PLUGIN_INVALID_DATABASE [{$id}] database [{$database}] is not one of ".implode(', ', self::DATABASES);
            }
        }

        if ($problems !== []) {
            throw InvalidPluginException::fromProblems($problems);
        }
    }

    /** @return list<string> */
    private function segments(string $path): array
    {
        $segments = preg_split('#[\\\\/]#', $path);

        return $segments === false ? [$path] : $segments;
    }
}
