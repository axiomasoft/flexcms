<?php

declare(strict_types=1);

namespace Chatom\Http\Internal\Routing;

use Chatom\Configuration\Data\RouteSettings;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Http\EndpointGroups;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Routing\Router;
use LogicException;
use Packman\Attributes\Internal;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Runs at RouteMatched, before any priority-sorted route middleware or controller can execute. */
#[Internal]
final readonly class RouteGroupGuard
{
    public function __construct(private Router $router, private RuntimeDefinitions $definitions) {}

    public function __invoke(RouteMatched $event): void
    {
        $route = $event->route;
        $id = $route->getAction('chatom_group');

        if (! HttpRoutePolicy::isContributed($this->router, $route)) {
            return;
        }
        $settings = $this->definitions->get(RouteSettings::class);
        // Unversioned caches cannot identify individual adapters reliably. If any adapter is
        // disabled, refuse their entire old Chatom surface with 404 until the cache is rebuilt.
        $enabled = $settings->enabled && $settings->coreEnabled && (is_string($id)
            ? $id === EndpointGroups::CORE_API || str_starts_with($id, 'chatom.core.endpoint.')
            : $settings->disabledGroups === []);
        foreach ($this->definitions->plugins->routeGroups as $group) {
            if ($group->id === $id) {
                $enabled = HttpRoutePolicy::enabled($settings, $group);
            }
        }

        if (! $enabled) {
            throw new NotFoundHttpException;
        }

        if (! is_string($id) || $route->getAction('chatom_fingerprint') !== HttpRoutePolicy::fingerprint($this->definitions)) {
            throw new LogicException('HTTP_ROUTE_CACHE_STALE: contributed routes lack ownership metadata or differ from effective config/definitions; rebuild config, chatom:optimize and route:cache, then restart workers');
        }
        RouteContributionLoader::assertContext($this->router, $route, $settings);
    }
}
