<?php

declare(strict_types=1);

namespace AzGuard\Filament\Internal\Authorization;

use AzGuard\Exceptions\Configuration\InvalidConfigurationException;
use AzGuard\Filament\Concerns\AuthorizesResource;
use AzGuard\Filament\Internal\Reflection\ClassTraits;
use BackedEnum;
use Filament\Resources\Pages\ManageRelatedRecords;
use Filament\Resources\Pages\Page as ResourcePage;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Resources\Resource as FilamentResource;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Packman\Attributes\Internal;
use ReflectionProperty;
use UnitEnum;

/**
 * Static Livewire, Resource, and RelationManager reflection helpers for Filament surface authorization.
 *
 * @internal
 */
#[Internal]
final class FilamentSurfaceInspector
{
    /**
     * The snake_case ability of an action of Filament: `viewAny` is `view_any`.
     */
    public static function ability(string|UnitEnum $action): string
    {
        $name = match (true) {
            $action instanceof BackedEnum => (string) $action->value,
            $action instanceof UnitEnum => $action->name,
            default => $action,
        };

        return Str::snake($name);
    }

    /**
     * The resource that authorizes the records of a Livewire component: the resource of a resource page, or the resource
     * of a relation manager; null when it is not authorized by AzGuard.
     *
     * @return class-string<FilamentResource>|null
     */
    public static function resourceOf(mixed $component): ?string
    {
        $resource = match (true) {
            $component instanceof RelationManager => self::relationResource($component::class),
            $component instanceof ManageRelatedRecords => $component::getRelatedResource() ?? $component::getResource(),
            $component instanceof ResourcePage => $component::getResource(),
            default => null,
        };

        return $resource !== null && self::authorizes($resource) ? $resource : null;
    }

    /**
     * The resource whose permissions decide a relation manager: its related resource, or `$azguardResource`.
     *
     * @param  class-string<RelationManager>  $relationManager
     * @return class-string<FilamentResource>|null
     */
    public static function relationResource(string $relationManager): ?string
    {
        $resource = $relationManager::getRelatedResource();

        if ($resource === null && property_exists($relationManager, 'azguardResource')) {
            $resource = new ReflectionProperty($relationManager, 'azguardResource')->getValue();
        }

        return is_string($resource) && self::authorizes($resource) ? $resource : null;
    }

    /**
     * The resource and the record whose relation a relation manager or a related-records page changes; null when
     * the component is neither or the owner has no record to decide on.
     *
     * @return array{class-string<FilamentResource>, Model}|null
     */
    public static function ownerOf(mixed $component): ?array
    {
        if ($component instanceof RelationManager) {
            $page = $component->getPageClass();
            $record = $component->getOwnerRecord();
        } elseif ($component instanceof ManageRelatedRecords) {
            $page = $component::class;
            $record = $component->getRecord();
        } else {
            return null;
        }
        $resource = is_a($page, ResourcePage::class, true) ? $page::getResource() : null;

        return is_string($resource) && is_subclass_of($resource, FilamentResource::class) ? [$resource, $record] : null;
    }

    /**
     * The ability of the owner resource that changing the relation of a manager needs: the one the manager declares with
     * `protected static ?string $azguardRelationAbility`, otherwise `update`.
     *
     * @param  class-string  $manager
     *
     * @throws InvalidConfigurationException when the declared ability is not snake_case
     */
    public static function relationAbility(string $manager): string
    {
        return self::declaredRelationAbility($manager) ?? 'update';
    }

    /**
     * @param  class-string  $manager
     *
     * @throws InvalidConfigurationException
     */
    public static function declaredRelationAbility(string $manager): ?string
    {
        if (! property_exists($manager, 'azguardRelationAbility')) {
            return null;
        }
        $ability = new ReflectionProperty($manager, 'azguardRelationAbility')->getValue();

        if ($ability === null) {
            return null;
        }

        if (! is_string($ability) || preg_match('/\A[a-z][a-z0-9_]*\z/', $ability) !== 1) {
            throw InvalidConfigurationException::failing(
                'filament_relation_ability',
                $manager.' declares the relation ability "'.(is_string($ability) ? $ability : get_debug_type($ability))
                .'", which is not snake_case (lowercase letters, digits and "_").',
            );
        }

        return $ability;
    }

    /**
     * Whether a resource class decides through AzGuard.
     *
     * @phpstan-assert-if-true class-string<FilamentResource> $resource
     */
    public static function authorizes(string $resource): bool
    {
        return is_subclass_of($resource, FilamentResource::class) && ClassTraits::has($resource, AuthorizesResource::class);
    }
}
