<?php

declare(strict_types=1);

namespace Flex\Runtime\Bootstrap;

use Flex\Kernel\Runtime\RuntimeTopology;
use Flex\Runtime\Data\TopologyOptions;
use Packman\Config\Contracts\ConfigReader;
use Packman\Config\Contracts\ConfigSection;

final class TopologySection implements ConfigSection
{
    public function key(): string
    {
        return 'topology';
    }

    public function settingsClass(): string
    {
        return TopologyOptions::class;
    }

    public function compile(ConfigReader $config): TopologyOptions
    {
        $handlers = [];
        foreach ($config->stringMap('handlers', []) as $operation => $handler) {
            if (! class_exists($handler)) {
                $config->fail('handlers.'.$operation, 'operation handler class does not exist');

                continue;
            }

            $handlers[$operation] = $handler;
        }

        $profiles = [];
        foreach ($config->subtree('profiles') as $profile => $routes) {
            if (! is_string($profile) || RuntimeTopology::tryFrom($profile) === null || ! is_array($routes)) {
                $config->fail('profiles.'.$profile, 'expected a route map for a supported topology');

                continue;
            }
            $profiles[$profile] = [];
            foreach ($routes as $operation => $target) {
                if (! is_string($operation) || $operation === '' || ! is_string($target) || $target === '') {
                    $config->fail('profiles.'.$profile, 'routes must map operations to targets');

                    continue;
                }

                $profiles[$profile][$operation] = $target;
            }
        }

        return new TopologyOptions($config->stringMap('routes', []), $config->stringList('apps', []), $handlers, $profiles);
    }
}
