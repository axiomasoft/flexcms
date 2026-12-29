<?php

declare(strict_types=1);

namespace Chatom\Http\Internal\Bootstrap;

use Chatom\Actors\Internal\Http\Middleware\ResolveChatomUser;
use Chatom\Authorization\Internal\Policies\MessagePolicy;
use Chatom\Authorization\Policies\ChannelPolicy;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Data\RouteSettings;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Http\EndpointGroups;
use Chatom\Http\Internal\Routing\CompiledRouteContribution;
use Chatom\Http\Internal\Routing\HttpRoutePolicy;
use Chatom\Http\Internal\Routing\RouteContributionLoader;
use Chatom\Http\Internal\Routing\RouteGroupGuard;
use Chatom\Messages\Models\Message;
use Closure;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Gate;
use Packman\Attributes\Internal;

/**
 * HTTP boot only: middleware alias, route loading and the Gate fallback policies.
 * Per-space authorization stays in the domain; this does not add a separate policy provider.
 */
#[Internal]
final class HttpBootstrap
{
    /** @param Closure(string): void $loadRoutesFrom */
    public static function boot(Application $app, string $routesRoot, Closure $loadRoutesFrom): void
    {
        self::routes($app, $routesRoot, $loadRoutesFrom);
        self::policies();
    }

    /** @param Closure(string): void $loadRoutesFrom */
    private static function routes(Application $app, string $routesRoot, Closure $loadRoutesFrom): void
    {
        /** @var Router $router */
        $router = $app->make('router');

        $router->aliasMiddleware('chatom.user', ResolveChatomUser::class);
        $app->make('events')->listen(RouteMatched::class, RouteGroupGuard::class);

        $settings = $app->make(RouteSettings::class);
        $definitions = $app->make(RuntimeDefinitions::class);

        if (! $settings->enabled || call_user_func([$app, 'routesAreCached'])) {
            return;
        }

        $groups = [];

        if ($settings->coreEnabled) {
            $groups[] = new CompiledRouteContribution('core', EndpointGroups::CORE_API, $routesRoot.'/api.php');
        }
        foreach ($definitions->plugins->routeGroups as $group) {
            if (HttpRoutePolicy::enabled($settings, $group)) {
                $groups[] = $group;
            }
        }

        if ($settings->coreEnabled) {
            foreach ($settings->endpoints as $group) {
                $groups[] = new CompiledRouteContribution('core', 'chatom.core.endpoint.'.$group->value, $routesRoot.'/endpoints/'.$group->value.'.php');
            }
        }
        (new RouteContributionLoader)->load($router, $groups, $settings, HttpRoutePolicy::fingerprint($definitions), $loadRoutesFrom);
    }

    /**
     * Register the default channel/message policies on the Gate as a generic
     * fallback: it lets a consumer whose actor is also Authenticatable use
     * Gate::authorize. The headless controller path resolves the policy per space
     * (SpacePolicyResolver), so a space's policy override applies there, not on the
     * Gate binding — acceptable for v1.
     */
    private static function policies(): void
    {
        Gate::policy(Channel::class, ChannelPolicy::class);
        Gate::policy(Message::class, MessagePolicy::class);
    }
}
