<?php

declare(strict_types=1);

namespace AzGuard\Panels\Internal;

use AzGuard\Catalog\Internal\PanelCatalog;
use AzGuard\Context\AssignmentScopeMode;
use AzGuard\Context\Internal\ContextIdentity;
use AzGuard\Contracts\Scopes\AssignmentScopeDefinition;
use AzGuard\Contracts\Sources\Source;
use AzGuard\Panels\Panel;
use AzGuard\Policies\PolicyBinding;
use Closure;
use Packman\Attributes\Internal;
use UnitEnum;

/**
 * Fingerprint of what a panel is built from: sha256 of canonical JSON of its normalized metadata.
 *
 * Keys are sorted and lists keep their order, so a reordered list is a different panel: plugins attached in another
 * order give another fingerprint. A closure is recorded as `closure` and an object by its class: neither closures
 * nor model instances are serialized. The fingerprint of a compiled panel adds its catalog to the fingerprint of the
 * recipe; the recipe part alone decides whether a cached catalog belongs to the panel.
 */
#[Internal]
final class PanelFingerprint
{
    /**
     * @param  list<array<string, string>>|null  $sources  resolved names and classes; the recipe is used when null
     * @param  array<string, mixed>|null  $discovery  folder names, roots and file hashes
     */
    public static function of(Panel $panel, PanelRecipe $recipe, ?array $sources = null, ?array $discovery = null): string
    {
        $metadata = self::metadata($panel, $recipe);

        if ($sources !== null) {
            $metadata['sources'] = $sources;
        }

        if ($discovery !== null) {
            $metadata['discovery'] = $discovery;
        }

        return hash('sha256', json_encode(
            self::canonical($metadata),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        ));
    }

    /**
     * The fingerprint of a panel with its catalog: equal for a catalog built from the sources and one read from the cache.
     */
    public static function withCatalog(string $recipe, PanelCatalog $catalog): string
    {
        return hash('sha256', $recipe.json_encode(
            self::canonical($catalog->snapshot()),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        ));
    }

    /**
     * @return array<string, mixed>
     */
    public static function metadata(Panel $panel, PanelRecipe $recipe): array
    {
        $hooks = [];

        foreach (PanelRecipe::HOOK_LISTS as $list) {
            $hooks[$list] = array_map(self::name(...), PanelCompiler::items($recipe, $list));
        }

        $options = array_map(static fn (object $options): mixed => CanonicalMetadata::metadata($options), $panel->optionObjects());
        $participants = array_map(static fn (array $participant): array => ['class' => is_string($participant['participant']) ? $participant['participant'] : $participant['participant']::class, 'tables' => $participant['tables']],
            $panel->participants());

        return [
            'id' => $panel->id(),
            'prefix' => $panel->prefix(),
            'default' => $panel->isDefault(),
            'settings' => array_map(
                static fn (array $setting): bool|int|string|null => $setting['value'],
                $panel->settings()->toArray(),
            ),
            'subjects' => $recipe->subjects(),
            'enums' => $recipe->enums(),
            'roles' => $recipe->roles(),
            'role_origins' => self::roleOrigins($recipe),
            'discover' => self::discover($recipe),
            'policies' => array_map(self::policy(...), $recipe->items(PanelRecipe::POLICIES)),
            'plugins' => $panel->pluginIds(),
            'sources' => array_map(
                static fn (Source|string $source): array => $source instanceof Source
                    ? ['class' => $source::class, 'id' => $source->id()]
                    : ['name' => $source],
                $recipe->sources(),
            ),
            'hooks' => $hooks,
            'tenants' => [
                'mode' => $panel->tenants()->mode()->value,
                'definition' => $panel->tenants()->definition() === null ? null : [
                    'type' => $panel->tenants()->definition()->type(),
                    'model' => $panel->tenants()->definition()->model(),
                ],
                'membership' => self::name($panel->tenants()->membership()),
                'global_roles' => $panel->tenants()->globalRoles(),
                ...($panel->tenants()->directoryClass() === null ? [] : ['directory' => $panel->tenants()->directoryClass()]),
            ],
            'scopes' => [
                'mode' => ($panel->scopeDeclaration()->mode ?? AssignmentScopeMode::None)->value,
                'definitions' => array_map(static fn (AssignmentScopeDefinition $definition): array => [
                    'type' => $definition->type(),
                    'class' => $definition::class,
                    'model' => $definition->model(),
                    'configuration' => CanonicalMetadata::componentMetadata($definition),
                    'components' => array_map(CanonicalMetadata::componentMetadata(...), ContextIdentity::describe($definition)->components),
                ], $panel->scopeDefinitions()),
                'directories' => $panel->scopeDeclaration()->directories ?? [],
                'evaluator' => $panel->scopeDeclaration()?->evaluator,
            ],
            'resource_scopes' => array_map(
                static fn (mixed $scope): array => is_array($scope)
                    ? ['resource' => self::name($scope['resource'] ?? null), 'resolver' => self::name($scope['resolver'] ?? null)]
                    : [],
                PanelCompiler::items($recipe, PanelRecipe::RESOURCE_SCOPES),
            ),
            ...($options === [] ? [] : ['options' => $options]),
            ...($participants === [] ? [] : ['participants' => $participants]),
            ...($panel->subjectResolver() === null ? [] : ['subject_resolver' => self::name($panel->subjectResolver())]),
        ];
    }

    /** @return array<string, list<string>> */
    private static function roleOrigins(PanelRecipe $recipe): array
    {
        $owners = [];
        foreach ($recipe->layered(PanelRecipe::ROLES) as $record) {
            $origin = $record['origin'];
            $label = $origin['kind'] === PanelRecipe::PLUGIN ? PanelRecipe::PLUGIN.':'.$origin['plugin'] : $origin['kind'];
            foreach (is_array($record['value']) ? $record['value'] : [] as $role) {
                if (is_string($role) && ! in_array($label, $owners[$role] ?? [], true)) {
                    $owners[$role][] = $label;
                }
            }
        }

        return $owners;
    }

    /**
     * @return list<array{path: string, namespace: ?string, origin: string}>
     */
    private static function discover(PanelRecipe $recipe): array
    {
        $roots = [];

        foreach ($recipe->layered(PanelRecipe::DISCOVER) as $record) {
            $origin = $record['origin'];
            $label = $origin['kind'] === PanelRecipe::PLUGIN ? PanelRecipe::PLUGIN.':'.$origin['plugin'] : $origin['kind'];

            foreach (is_array($record['value']) ? $record['value'] : [] as $root) {
                if (! is_array($root) || ! is_string($root['path'] ?? null)) {
                    continue;
                }

                $namespace = $root['namespace'] ?? null;
                $roots[] = [
                    'path' => $root['path'],
                    'namespace' => is_string($namespace) ? $namespace : null,
                    'origin' => $label,
                ];
            }
        }

        return $roots;
    }

    /** @return array<string, string|null>|string */
    private static function policy(mixed $item): array|string
    {
        if ($item instanceof PolicyBinding) {
            $permission = $item->permission instanceof UnitEnum
                ? $item->permission::class.'::'.$item->permission->name
                : $item->permission;

            return [
                'permission' => $permission,
                'kind' => $item->kind,
                'policy' => $item->policy,
                'method' => $item->method,
                'ability' => $item->ability,
                'resource_model' => $item->resourceModel,
            ];
        }

        return self::name($item);
    }

    private static function name(mixed $item): string
    {
        return match (true) {
            $item instanceof Closure => 'closure',
            is_object($item) => $item::class,
            is_string($item) => $item,
            default => get_debug_type($item),
        };
    }

    private static function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map(self::canonical(...), $value);
    }
}
