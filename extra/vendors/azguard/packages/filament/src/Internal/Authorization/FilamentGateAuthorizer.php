<?php

declare(strict_types=1);

namespace AzGuard\Filament\Internal\Authorization;

use AzGuard\Exceptions\Authorization\VisibilityNotSupportedException;
use AzGuard\Exceptions\Changes\UnknownPermissionException;
use AzGuard\Exceptions\Configuration\InvalidConfigurationException;
use AzGuard\Facades\AzGuard;
use AzGuard\Filament\AzGuardPlugin;
use AzGuard\Filament\Internal\Reflection\ClassTraits;
use AzGuard\Kernel\Decision\AccessRequest;
use AzGuard\Kernel\Identity\PermissionKey;
use AzGuard\Laravel\Gate\GateBridge;
use AzGuard\Panels\Reads;
use Closure;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Resources\Resource as FilamentResource;
use Filament\Widgets\Widget;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Packman\Attributes\Internal;
use Throwable;
use UnitEnum;

/**
 * Runtime authorization and visibility scoping for Filament resources, pages, widgets, and Gate before checks.
 *
 * @internal
 */
#[Internal]
final class FilamentGateAuthorizer
{
    /**
     * @param  class-string<FilamentResource>  $resource
     * @param  Closure(): Response  $otherwise
     *
     * @throws InvalidConfigurationException when the slug of the resource is not a permission segment
     */
    public static function authorizeResource(FilamentContext $context, string $resource, string|UnitEnum $action, ?Model $record, Closure $otherwise): Response
    {
        if ($context->excludes('resources', $resource)) {
            return $otherwise();
        }

        try {
            if ($context->enforced() && ! in_array(FilamentSurfaceInspector::ability($action), ['view', 'view_any'], true)
                && $context->access()->definition()->settings()->reads() !== Reads::Primary) {
                return self::refused('azguard.filament.primary');
            }
        } catch (Throwable $error) {
            Log::warning('AzGuard: Filament authorization failed.', ['exception' => $error::class]);

            return self::refused('gate_error');
        }

        if ($context->enforced() && $record !== null) {
            try {
                if (! is_a($record, $resource::getModel(), true) || $record->getKey() === null) {
                    return self::refused('azguard.filament.resource');
                }
                $query = $record->newQuery();
                $query->getQuery()->useWritePdo();

                if (ClassTraits::has($record, SoftDeletes::class)
                    && in_array(FilamentSurfaceInspector::ability($action), ['restore', 'force_delete'], true)) {
                    $query->withoutGlobalScope(SoftDeletingScope::class);
                }
                $record = $query->find($record->getKey());

                if (! $record instanceof Model) {
                    return self::refused('azguard.filament.resource');
                }
            } catch (Throwable $error) {
                Log::warning('AzGuard: a Filament record could not be resolved.', ['exception' => $error::class]);

                return self::refused('gate_error');
            }
        }

        return self::decide($context, $context->resourceKey($resource, $action), $record, $otherwise);
    }

    /**
     * @param  class-string<Page>  $page
     * @param  Closure(): Response  $otherwise
     *
     * @throws InvalidConfigurationException when the slug of the page is not a permission segment
     */
    public static function authorizePage(FilamentContext $context, string $page, Closure $otherwise): Response
    {
        if ($context->excludes('pages', $page)) {
            return $otherwise();
        }

        return self::decide($context, $context->pageKey($page), null, $otherwise);
    }

    /**
     * @param  class-string<Widget>  $widget
     * @param  Closure(): Response  $otherwise
     *
     * @throws InvalidConfigurationException when the key of the widget is not a permission segment
     */
    public static function authorizeWidget(FilamentContext $context, string $widget, Closure $otherwise): Response
    {
        if ($context->excludes('widgets', $widget)) {
            return $otherwise();
        }

        return self::decide($context, $context->widgetKey($widget), null, $otherwise);
    }

    /**
     * @template TModel of Model
     *
     * @param  class-string<FilamentResource>  $resource
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     *
     * @throws VisibilityNotSupportedException when the guard panel cannot filter this query exactly
     */
    public static function scopeVisibleQuery(FilamentContext $context, string $resource, Builder $query): Builder
    {
        if (! $context->enforced() || $context->excludes('resources', $resource)) {
            return $query;
        }
        $key = $context->resourceKey($resource, 'view');
        $access = $context->access();

        if (! $access->catalog()->has($key)) {
            Log::warning('AzGuard: a Filament resource is shown without its view permission.', ['panel' => $context->guardPanel(), 'permission' => $key]);

            return $query->whereKey([]);
        }

        return $access->visibility()->visibleTo($access->definition(), $query, $context->subject($access), $key);
    }

    /**
     * @param  list<string>  $abilities
     * @param  array<mixed>  $arguments
     */
    public static function beforeForAbilities(bool $enforced, array $abilities, string $ability, array $arguments = [], ?AzGuardPlugin $plugin = null): ?bool
    {
        if (! $enforced) {
            return null;
        }
        $model = $arguments[0] ?? null;
        $model = match (true) {
            $model instanceof Model => $model::class,
            is_string($model) && is_subclass_of($model, Model::class) => $model,
            default => null,
        };
        $name = FilamentSurfaceInspector::ability($ability);

        if ($model === null || (! in_array($name, $abilities, true) && $plugin?->guardsModelAbility($model, $name) !== true)) {
            return null;
        }
        $gate = app(Gate::class);

        if ($gate->has($ability)) {
            return null;
        }
        $policy = $gate->getPolicyFor($model);

        if (! is_object($policy)) {
            return false;
        }

        // A policy that does not define this ability must not fall through to Filament's allow.
        $method = str_contains($ability, '-') ? Str::camel($ability) : $ability;

        // Laravel only calls a policy's before hook when the ability itself is callable. Filament does not invoke
        // that hook either when it falls back here, so a before method alone cannot own a missing ability.
        return method_exists($policy, $method) ? null : false;
    }

    public static function refused(string $code): Response
    {
        return Response::deny(code: $code)->withStatus(403);
    }

    /**
     * @param  Closure(): Response  $otherwise
     */
    private static function decide(FilamentContext $context, string $key, ?Model $record, Closure $otherwise): Response
    {
        $enforced = $context->enforced();
        $guardPanel = null;

        try {
            $guardPanel = $context->plugin->getGuardPanel();

            if ($guardPanel === null) {
                return $enforced ? self::refused('gate_error') : $otherwise();
            }

            $access = AzGuard::panel($guardPanel);
            $subject = $context->subject($access);

            if ($subject === null) {
                return $enforced ? self::refused('azguard.filament.subject') : $otherwise();
            }

            $request = AccessRequest::for($subject, PermissionKey::of($guardPanel, $key))->on(null, $record);
            $user = Filament::auth()->user();

            if ($user !== null && $access->definition()->subjectResolver() === null) {
                $request = $request->withSubjectModel($user);
            }

            return GateBridge::toGateResult($access->decide($request));
        } catch (UnknownPermissionException) {
            if (! $enforced) {
                return $otherwise();
            }
            Log::warning('AzGuard: a Filament permission has no definition.', ['panel' => $guardPanel, 'permission' => $key]);

            return self::refused('azguard.filament.definition');
        } catch (Throwable $error) {
            Log::warning('AzGuard: Filament authorization failed.', ['panel' => $guardPanel, 'permission' => $key, 'exception' => $error::class]);

            return self::refused('gate_error');
        }
    }
}
