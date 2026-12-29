<?php

declare(strict_types=1);

namespace AzGuard\Panels\Internal;

use AzGuard\Context\AssignmentScopeDeclaration;
use AzGuard\Context\AssignmentScopeMode;
use AzGuard\Context\Internal\ContextIdentity;
use AzGuard\Contracts\Scopes\AssignmentScopeDefinition;
use AzGuard\Contracts\Scopes\AssignmentScopeDirectory;
use AzGuard\Contracts\Scopes\AssignmentScopeEvaluator;
use AzGuard\Exceptions\Configuration\InvalidConfigurationException;
use AzGuard\Exceptions\Definitions\DefinitionException;
use AzGuard\Exceptions\Plugins\PluginConflictException;
use AzGuard\Kernel\Identity\IdentityCodec;
use AzGuard\Kernel\Internal\Narrow;
use AzGuard\Tenancy\TenantMode;
use AzGuard\Tenancy\TenantPolicy;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Packman\Attributes\Internal;
use Throwable;

/**
 * @internal Compiles and validates assignment-scope declarations contributed across panel layers.
 *
 * @phpstan-import-type Record from PanelRecipe
 */
#[Internal]
final class ScopeDeclarationCompiler
{
    /**
     * The merged scope declaration of the panel and its definitions by alias; no contribution means no declaration
     * (`AssignmentScopeMode::None`).
     *
     * The mode comes from the highest layer, the last record inside it; plugins that disagree on the mode are a
     * conflict unless the provider sets one. Definitions of every layer are collected by alias: contributions of one
     * alias are identical or conflict, never merged; directories are collected by alias (a directory the definition's
     * description names wins over the declared one) and one evaluator at most is named.
     *
     * @return array{?AssignmentScopeDeclaration, array<string, AssignmentScopeDefinition>}
     *
     * @throws DefinitionException
     * @throws InvalidConfigurationException
     * @throws PluginConflictException
     */
    public function compile(PanelRecipe $recipe, TenantPolicy $tenants, ?Container $container): array
    {
        $panel = $recipe->panelId();
        $records = $this->scopeRecords($recipe);

        if ($records === []) {
            return [null, []];
        }
        $mode = AssignmentScopeMode::None;
        $pluginModes = [];
        $hasProvider = false;
        $declarations = [];

        foreach ($records as $record) {
            $declared = $record['value'];

            if (! $declared instanceof AssignmentScopeDeclaration) {
                throw new DefinitionException('Panel '.$panel.' requires an assignment scope declaration object.');
            }
            $hasProvider = $hasProvider || $record['origin']['kind'] === PanelRecipe::PROVIDER;

            if ($record['origin']['kind'] === PanelRecipe::PLUGIN) {
                $pluginModes[$declared->mode->value] = true;
            }
            $mode = $declared->mode;
            $declarations[] = $declared;
        }

        if (! $hasProvider && count($pluginModes) > 1) {
            throw new PluginConflictException('Plugins of panel '.$panel.' set conflicting assignment scope modes; set the mode in the panel provider.');
        }
        $evaluator = $this->scopeEvaluator($panel, $declarations);
        $definitions = $this->scopes($panel, $declarations, $tenants, $mode, $this->evaluator($panel, $evaluator, $container));

        if ($mode === AssignmentScopeMode::Required && $definitions === []) {
            throw new DefinitionException('Panel '.$panel.' requires an assignment scope but registers no definitions.');
        }

        return [new AssignmentScopeDeclaration(
            mode: $mode,
            definitions: array_values($definitions),
            directories: $this->scopeDirectories($panel, $declarations, $definitions),
            evaluator: $evaluator,
        ), $definitions];
    }

    /** @return list<Record> scope layers from lowest to highest scalar precedence */
    private function scopeRecords(PanelRecipe $recipe): array
    {
        $records = $recipe->layered(PanelRecipe::SCOPES);

        return [
            ...array_filter($records, static fn (array $record): bool => $record['origin']['kind'] === PanelRecipe::CONFIGURE),
            ...array_filter($records, static fn (array $record): bool => $record['origin']['kind'] === PanelRecipe::PLUGIN),
            ...array_filter($records, static fn (array $record): bool => $record['origin']['kind'] === PanelRecipe::PROVIDER),
        ];
    }

    /**
     * @param  list<AssignmentScopeDeclaration>  $declarations
     * @return array<string, AssignmentScopeDefinition>
     *
     * @throws DefinitionException
     * @throws InvalidConfigurationException
     */
    private function scopes(string $panel, array $declarations, TenantPolicy $tenants, AssignmentScopeMode $mode, ?AssignmentScopeEvaluator $evaluator): array
    {
        $compiled = [];

        foreach ($declarations as $declaration) {
            foreach (Narrow::iterable($declaration->definitions) as $definition) {
                if (! $definition instanceof AssignmentScopeDefinition) {
                    throw new DefinitionException('Panel '.$panel.' requires assignment scope definition objects in its scope declaration, got '.LayerPrecedence::describe($definition).'.');
                }

                try {
                    IdentityCodec::assertTypeAlias($definition->type());
                } catch (Throwable $error) {
                    throw new DefinitionException('Panel '.$panel.' has an invalid assignment scope type.', previous: $error);
                }
                $model = $definition->model();

                if ($model !== null && ! is_subclass_of($model, Model::class)) {
                    throw new DefinitionException('Panel '.$panel.' scope '.$definition->type().' declares an invalid Eloquent model.');
                }

                $description = ContextIdentity::describe($definition);

                // Without an owner every record belongs to the global tenant: no tenant could ever own the scope.
                if ($tenants->mode() === TenantMode::Required && ! $description->tenantOwner) {
                    throw InvalidConfigurationException::failing('tenant_scope', 'Tenant panel '.$panel.' requires an authoritative tenant owner for assignment scope '
                        .$definition->type().': give the model definition an explicit owner callback.');
                }

                if ($evaluator === null && $mode !== AssignmentScopeMode::None && $description->components !== []) {
                    throw new DefinitionException('Panel '.$panel.' declares filters on assignment scope '.$definition->type().' without an evaluator that applies them.');
                }
                $evaluator?->validate($definition, null);
                $existing = $compiled[$definition->type()] ?? null;

                // Contributions of one alias are identical or conflict; their components are never merged.
                if ($existing !== null && ($existing::class !== $definition::class || $existing->type() !== $definition->type()
                    || $existing->model() !== $definition->model()
                    || CanonicalMetadata::componentMetadata($existing) !== CanonicalMetadata::componentMetadata($definition))) {
                    throw new DefinitionException('Panel '.$panel.' declares conflicting assignment scope definitions for '.$definition->type().'.');
                }
                $compiled[$definition->type()] ??= $definition;
            }
        }

        return $compiled;
    }

    /**
     * The evaluator of the declaration for its build-time validation; without a container nothing is resolved and the
     * definitions are checked structurally only.
     *
     * @param  class-string<AssignmentScopeEvaluator>|null  $class
     *
     * @throws DefinitionException
     */
    private function evaluator(string $panel, ?string $class, ?Container $container): ?AssignmentScopeEvaluator
    {
        if ($class === null || $container === null) {
            return null;
        }
        $evaluator = $container->make($class);

        if (! $evaluator instanceof AssignmentScopeEvaluator) {
            throw new DefinitionException('Panel '.$panel.' assignment scope evaluator '.$class.' did not resolve to '.AssignmentScopeEvaluator::class.'.');
        }

        return $evaluator;
    }

    /**
     * @param  list<AssignmentScopeDeclaration>  $declarations
     * @param  array<string, AssignmentScopeDefinition>  $definitions
     * @return array<string, class-string<AssignmentScopeDirectory>>
     *
     * @throws DefinitionException
     */
    private function scopeDirectories(string $panel, array $declarations, array $definitions): array
    {
        $directories = [];

        foreach ($declarations as $declaration) {
            foreach (Narrow::iterable($declaration->directories) as $alias => $directory) {
                if (! is_string($alias) || ! is_string($directory) || ! is_subclass_of($directory, AssignmentScopeDirectory::class)) {
                    throw new DefinitionException('Panel '.$panel.' declares assignment scope directories as classes implementing '
                        .AssignmentScopeDirectory::class.' keyed by scope type, got '.LayerPrecedence::describe($directory).' for '.LayerPrecedence::describe($alias).'.');
                }

                if (! isset($definitions[$alias])) {
                    throw new DefinitionException('Panel '.$panel.' declares a directory for unknown assignment scope '.$alias.'.');
                }

                if (isset($directories[$alias]) && $directories[$alias] !== $directory) {
                    throw new DefinitionException('Panel '.$panel.' declares conflicting directories for assignment scope '.$alias.': '.$directories[$alias].' and '.$directory.'.');
                }
                $directories[$alias] = $directory;
            }
        }

        // The directory a definition names is the one of its type: the declared classes are the defaults.
        foreach ($definitions as $alias => $definition) {
            $own = ContextIdentity::describe($definition)->directory;

            if ($own !== null && ! is_subclass_of($own, AssignmentScopeDirectory::class)) {
                throw new DefinitionException('Panel '.$panel.' assignment scope '.$alias.' names a directory '.$own.' that does not implement '.AssignmentScopeDirectory::class.'.');
            }

            if ($own !== null) {
                $directories[$alias] = $own;
            }
        }

        return $directories;
    }

    /**
     * @param  list<AssignmentScopeDeclaration>  $declarations
     * @return class-string<AssignmentScopeEvaluator>|null
     *
     * @throws DefinitionException
     */
    private function scopeEvaluator(string $panel, array $declarations): ?string
    {
        $evaluator = null;

        foreach ($declarations as $declaration) {
            if ($declaration->evaluator === null) {
                continue;
            }

            if (! is_subclass_of($declaration->evaluator, AssignmentScopeEvaluator::class)) {
                throw new DefinitionException('Panel '.$panel.' names an assignment scope evaluator '.$declaration->evaluator.' that does not implement '
                    .AssignmentScopeEvaluator::class.'.');
            }

            if ($evaluator !== null && $evaluator !== $declaration->evaluator) {
                throw new DefinitionException('Panel '.$panel.' declares conflicting assignment scope evaluators '.$evaluator.' and '.$declaration->evaluator.'.');
            }
            $evaluator = $declaration->evaluator;
        }

        return $evaluator;
    }
}
