<?php

declare(strict_types=1);

namespace Chatom\Http\Internal\Routing;

use Chatom\Configuration\Data\RouteSettings;
use Chatom\Configuration\Exceptions\InvalidConfigurationException;
use Chatom\Configuration\Internal\Services\DefinitionsCodec;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Http\EndpointGroups;
use Chatom\Http\RouteDependencyProfile;
use Chatom\Plugins\Internal\CompiledPluginGraph;
use Illuminate\Routing\CompiledRouteCollection;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Packman\Attributes\Internal;
use Packman\Config\Contracts\ConfigSection;
use WeakMap;

/** Effective config generation. No env/file reads during dispatch. */
#[Internal]
final class HttpRoutePolicy
{
    /** @param array<class-string, object> $compiledSettings */
    public static function validate(RouteSettings $settings, CompiledPluginGraph $graph, array $compiledSettings): void
    {
        $known = [];
        foreach ($graph->routeGroups as $group) {
            $known[] = $group->id;
        }
        $problems = [];
        foreach ($settings->disabledGroups as $id) {
            if (! in_array($id, $known, true)) {
                $problems[] = "HTTP_UNKNOWN_DISABLED_GROUP {$id}: remove stale chatom.route.disabled_groups entry after uninstalling its package";
            }
        }
        foreach ($graph->routeGroups as $group) {
            if (! self::enabled($settings, $group) || $group->requiresEndpointGroups === []) {
                continue;
            }
            $required = true;
            foreach ($graph->identities['config'] ?? [] as $claim) {
                if ($claim['owner'] !== $group->owner) {
                    continue;
                }
                foreach ($compiledSettings as $value) {
                    // Config ownership comes from the compiler, not an arbitrary settings object of another package.
                    if ($value instanceof RouteDependencyProfile && is_a($claim['handler'], ConfigSection::class, true)
                        && (new $claim['handler'])->settingsClass() === $value::class) {
                        $required = $required && $value->requiresEndpointGroups();
                    }
                }
            }

            if (! $required) {
                continue;
            }
            foreach ($group->requiresEndpointGroups as $dependency) {
                $available = $dependency === EndpointGroups::CORE_API && $settings->enabled && $settings->coreEnabled;
                foreach ($graph->routeGroups as $candidate) {
                    $available = $available || ($candidate->id === $dependency && self::enabled($settings, $candidate));
                }

                if (! $available) {
                    $problems[] = "HTTP_ENDPOINT_DEPENDENCY {$group->owner} {$group->id} requires {$dependency}; enable the adapter or explicitly select the owner's headless/custom HTTP profile";
                }
            }
        }

        if ($problems !== []) {
            throw InvalidConfigurationException::fromProblems($problems);
        }
    }

    public static function enabled(RouteSettings $settings, CompiledRouteContribution $group): bool
    {
        return $settings->enabled && $group->enabled && ! in_array($group->id, $settings->disabledGroups, true);
    }

    public static function isContributed(Router $router, Route $route): bool
    {
        if (is_string($route->getAction('chatom_group'))) {
            return true;
        }

        // Pre-metadata compiled route cache must still refuse stale chatom routes before execution.
        $name = $route->getName();

        return $router->getRoutes() instanceof CompiledRouteCollection
            && is_string($name) && str_starts_with($name, 'chatom.')
            && in_array('chatom.user', $route->middleware(), true);
    }

    public static function fingerprint(RuntimeDefinitions $definitions): string
    {
        /** @var WeakMap<RuntimeDefinitions, string> $fingerprints */
        static $fingerprints = new WeakMap;

        return $fingerprints[$definitions] ??= hash('sha256', serialize((new DefinitionsCodec)->encode([
            $definitions->get(RouteSettings::class), $definitions->plugins->routeGroups,
            array_filter($definitions->settings, static fn (object $value): bool => $value instanceof RouteDependencyProfile),
        ])));
    }
}
