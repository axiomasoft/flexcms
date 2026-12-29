<?php

declare(strict_types=1);

namespace AzGuard\Filament\Authorization;

use AzGuard\Exceptions\Authorization\VisibilityNotSupportedException;
use AzGuard\Exceptions\Configuration\InvalidConfigurationException;
use AzGuard\Filament\Internal\Authorization\FilamentContext;
use Closure;
use Filament\Pages\Page;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Resources\Resource as FilamentResource;
use Filament\Widgets\Widget;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Packman\Attributes\Api;
use UnitEnum;

use function Filament\get_authorization_response;

/**
 * Decides the resources, relation managers, pages and widgets of a Filament panel in the guard panel of its plugin, by
 * the class that asks, never by a model.
 *
 * A resource asks for `{slug}.{ability}`, a page for `pages.{slug}`, a widget for `widgets.{name}`; a record goes to the
 * guard panel as the resource of the decision, so its scope resolvers find the context. With `enforce()` every failure
 * of an input is a refusal: no user, a user who holds no roles or whom the guard panel does not accept, a permission
 * without a definition. Without `enforce()` the permissions that the guard panel defines are decided the same way and
 * the rest is left to Filament. A class excluded by the plugin, and every class of a Filament panel without the plugin,
 * is left to Filament.
 *
 * `visible()` limits a query of a resource to the records the user may view, before any count or page is taken.
 * `before()` is the `Gate::before` hook of the package: inside a Filament panel that enforces, it refuses an ability of
 * Filament on a model that has neither a policy nor a Gate ability, the check that Filament would otherwise allow. It
 * never allows anything.
 */
#[Api(since: '1.0')]
final class FilamentGate
{
    /**
     * @param  class-string<FilamentResource>  $resource
     *
     * @throws InvalidConfigurationException when the slug of the resource is not a permission segment
     */
    public static function resource(string $resource, string|UnitEnum $action, ?Model $record = null): Response
    {
        $filament = static function () use ($resource, $action, $record): Response {
            if ($resource::shouldSkipAuthorization()) {
                return Response::allow();
            }

            return get_authorization_response($action, $record ?? $resource::getModel(), $resource::shouldCheckPolicyExistence());
        };
        $context = FilamentContext::current();

        return $context === null ? $filament() : $context->authorizeResource($resource, $action, $record, $filament);
    }

    /**
     * A relation manager is decided as the resource it names: its related resource or `$azguardResource`.
     *
     * @param  class-string<RelationManager>  $relationManager
     * @param  (Closure(): Response)|null  $otherwise  what Filament decides when AzGuard does not
     */
    public static function relationManager(string $relationManager, string|UnitEnum $action, ?Model $record = null, ?Closure $otherwise = null): Response
    {
        $resource = FilamentContext::relationResource($relationManager);

        if ($resource !== null) {
            return self::resource($resource, $action, $record);
        }
        $context = FilamentContext::current();

        return $context?->enforced() === true ? FilamentContext::refused('azguard.filament.resource') : ($otherwise ?? Response::allow(...))();
    }

    /**
     * @param  class-string<Page>  $page
     * @param  (Closure(): Response)|null  $otherwise  what Filament decides when AzGuard does not
     *
     * @throws InvalidConfigurationException when the slug of the page is not a permission segment
     */
    public static function page(string $page, ?Closure $otherwise = null): Response
    {
        $otherwise ??= Response::allow(...);
        $context = FilamentContext::current();

        return $context === null ? $otherwise() : $context->authorizePage($page, $otherwise);
    }

    /**
     * @param  class-string<Widget>  $widget
     * @param  (Closure(): Response)|null  $otherwise  what Filament decides when AzGuard does not
     *
     * @throws InvalidConfigurationException when the key of the widget is not a permission segment
     */
    public static function widget(string $widget, ?Closure $otherwise = null): Response
    {
        $otherwise ??= Response::allow(...);
        $context = FilamentContext::current();

        return $context === null ? $otherwise() : $context->authorizeWidget($widget, $otherwise);
    }

    /**
     * Limits a query of a resource to the records the user may view (`{slug}.view`) when the Filament panel enforces;
     * otherwise the query is returned as it is.
     *
     * @template TModel of Model
     *
     * @param  class-string<FilamentResource>  $resource
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     *
     * @throws VisibilityNotSupportedException when the guard panel cannot filter this query exactly
     */
    public static function visible(string $resource, Builder $query): Builder
    {
        $context = FilamentContext::current();

        return $context === null ? $query : $context->scopeVisibleQuery($resource, $query);
    }

    /**
     * The `Gate::before` hook: false for an ability of Filament on a model without a policy or a Gate ability, inside a
     * Filament panel that enforces; null in every other case.
     *
     * @param  array<mixed>  $arguments
     */
    public static function before(?object $user, string $ability, array $arguments = []): ?bool
    {
        $context = FilamentContext::serving();

        return $context === null ? null : FilamentContext::beforeForPlugin($context->plugin, $user, $ability, $arguments);
    }
}
