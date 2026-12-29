<?php

declare(strict_types=1);

namespace Packman\Modules\Internal\Compiler;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Packman\Attributes\Internal;
use Packman\Modules\Contracts\Compiler\FieldCastRegistry;
use Packman\Modules\Data\Compiler\CompiledEntityField;
use Packman\Modules\Data\Entities\Entity;
use Packman\Modules\Data\Entities\EntityDefinition;
use Packman\Modules\Data\Entities\EntityField;
use Packman\Modules\Data\Entities\FieldDefinition;
use Packman\Modules\Data\Lifecycle\ModuleManifest;
use Packman\Modules\Enums\Entities\Capability;
use Packman\Modules\Exceptions\Compiler\CompilationException;

/**
 * Compiles Entity and EntityField pipeline stages and resolves entity handles,
 * declared capabilities, and model cast fallback definitions.
 */
#[Internal]
final readonly class EntityStageCompiler
{
    public function __construct(
        private CompilationValidator $validator = new CompilationValidator,
        private FieldCastRegistry $casts = new FieldCastMap,
    ) {}

    /**
     * @param  list<ModuleManifest>  $manifests
     * @return array<string, EntityDefinition>
     */
    public function applyEntities(array $manifests): array
    {
        $entities = [];

        foreach ($manifests as $manifest) {
            foreach ($manifest->extenders as $extender) {
                if (! $extender instanceof Entity) {
                    continue;
                }

                $definition = $this->compileEntity(manifest: $manifest, extender: $extender);

                if (isset($entities[$definition->handle])) {
                    throw CompilationException::duplicateEntityHandle(
                        handle: $definition->handle,
                        firstModule: $entities[$definition->handle]->module,
                        secondModule: $manifest->composerName,
                    );
                }

                $entities[$definition->handle] = $definition;
            }
        }

        return $entities;
    }

    /**
     * @param  list<ModuleManifest>  $manifests
     * @param  array<string, EntityDefinition>  $entities
     * @return list<CompiledEntityField>
     */
    public function applyEntityFields(array $manifests, array $entities): array
    {
        $compiled = [];

        foreach ($manifests as $manifest) {
            foreach ($manifest->extenders as $extender) {
                if (! $extender instanceof EntityField) {
                    continue;
                }

                $target = $entities[$extender->entityHandle] ?? null;
                $this->validator->validateEntityHandleKnown(
                    declaringComposerName: $manifest->composerName,
                    entityHandle: $extender->entityHandle,
                    known: $target !== null,
                );

                /** @var EntityDefinition $target */
                $compiled[] = new CompiledEntityField(
                    extender: $extender,
                    declaringModule: $manifest->composerName,
                    sleeping: $target->module !== $manifest->composerName,
                );
            }
        }

        return $compiled;
    }

    public function resolvedHandle(ModuleManifest $manifest, Entity $extender): string
    {
        $prefix = $manifest->tablePrefix ?? throw CompilationException::tablePrefixInvariantBypassed($manifest->composerName);

        return $extender->handle ?? sprintf('%s.%s', $prefix, Str::snake(class_basename($extender->model)));
    }

    /** @return list<Capability> */
    public function capabilitiesFor(Entity $extender): array
    {
        $capabilities = [];

        if ($extender->isSearchable) {
            $capabilities[] = Capability::Searchable;
        }

        if ($extender->isAuditable) {
            $capabilities[] = Capability::Auditable;
        }

        if ($extender->hasCustomFields) {
            $capabilities[] = Capability::CustomFields;
        }

        if ($extender->isWorkflowable) {
            $capabilities[] = Capability::Workflowable;
        }

        if ($extender->isCommentable) {
            $capabilities[] = Capability::Commentable;
        }

        if ($extender->isDocumentable) {
            $capabilities[] = Capability::Documentable;
        }

        foreach ($extender->declaredCapabilities as $capability) {
            if (! in_array($capability, $capabilities, true)) {
                $capabilities[] = $capability;
            }
        }

        return $capabilities;
    }

    /**
     * Falls back to introspecting the model's `$casts` when the extender
     * doesn't declare fields explicitly.
     *
     * @param  class-string  $model
     * @return list<FieldDefinition>
     *
     * @internal spec: B-10 §4.2
     */
    public function introspectCasts(string $model): array
    {
        $instance = new $model;
        assert($instance instanceof Model);

        $fields = [];

        foreach ($instance->getCasts() as $attribute => $cast) {
            $fields[] = new FieldDefinition(handle: $attribute, type: $this->mapCastType($cast));
        }

        return $fields;
    }

    private function compileEntity(ModuleManifest $manifest, Entity $extender): EntityDefinition
    {
        $modulePrefix = $manifest->tablePrefix;

        if ($modulePrefix === null) {
            // Guarded by CompilationValidator::validateRequiredFields() before the pipeline
            // starts (entity owners declare their prefix, no auto-derivation from the composer
            // name); this branch only matters if compileEntity() is ever reached directly.
            // Distinct throw: a validation bypass, not an ordinary rejection.
            throw CompilationException::tablePrefixInvariantBypassed($manifest->composerName);
        }

        $handle = $extender->handle ?? sprintf('%s.%s', $modulePrefix, Str::snake(class_basename($extender->model)));
        $table = $extender->table ?? $modulePrefix.'_'.Str::snake(Str::plural(class_basename($extender->model)));

        if (! str_starts_with($table, $modulePrefix.'_')) {
            throw CompilationException::tablePrefixMismatch(composerName: $manifest->composerName, table: $table, expectedPrefix: $modulePrefix);
        }

        $labelSingular = $extender->labelSingular ?? Str::headline(class_basename($extender->model));

        return new EntityDefinition(
            handle: $handle,
            model: $extender->model,
            table: $table,
            module: $manifest->composerName,
            labelSingular: $labelSingular,
            labelPlural: $extender->labelPlural ?? Str::plural($labelSingular),
            capabilities: $this->capabilitiesFor($extender),
            fields: $extender->fieldDefinitions ?? $this->introspectCasts($extender->model),
            titleAttribute: $extender->titleAttribute,
        );
    }

    /** @return 'string'|'int'|'decimal'|'bool'|'date'|'datetime'|'json'|'money'|'relation'|'enum' */
    private function mapCastType(string $cast): string
    {
        $registered = $this->casts->typeFor($cast);

        if ($registered !== null) {
            return $registered;
        }

        return match (true) {
            in_array($cast, ['int', 'integer'], true) => 'int',
            str_starts_with($cast, 'decimal:') => 'decimal',
            in_array($cast, ['bool', 'boolean'], true) => 'bool',
            $cast === 'date' => 'date',
            str_starts_with($cast, 'datetime') || str_starts_with($cast, 'immutable_datetime') => 'datetime',
            in_array($cast, ['array', 'json', 'collection', 'object'], true) => 'json',
            default => 'string',
        };
    }
}
