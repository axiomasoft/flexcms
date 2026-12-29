<?php

declare(strict_types=1);

namespace Packman\Schema;

use Illuminate\Database\Connection;
use InvalidArgumentException;
use Packman\Attributes\Api;
use Packman\Schema\Contracts\Compiler\SchemaComponent;
use Packman\Schema\Contracts\Compiler\SchemaDdlWriter;
use Packman\Schema\Data\Compiler\CompiledSchemaPlan;
use Packman\Schema\Data\Compiler\SchemaSpace;
use Packman\Schema\Exceptions\InvalidSchemaException;
use Packman\Schema\Internal\Compiler\SchemaCompiler;
use Packman\Schema\Internal\Contracts\SchemaWriter;
use Packman\Schema\Internal\Services\ConnectionIdentity;
use Packman\Schema\Internal\Services\DdlWriterAdapter;
use Packman\Schema\Internal\Services\LiveSchemaWriter;
use Packman\Schema\Internal\Services\SpaceSchemaFactory;

/**
 * Public facade for compiling {@see SchemaComponent} definitions against {@see SchemaSpace} targets
 * and constructing {@see SpaceSchema} contexts backed by a {@see SchemaDdlWriter}.
 */
#[Api(since: '1.1')]
final readonly class SchemaPlanner
{
    /**
     * @param  list<SchemaComponent>  $components
     * @param  list<SchemaSpace>  $spaces
     * @param  array<string, string>  $identities  connection name => {@see self::connectionIdentity()}
     *
     * @throws InvalidSchemaException
     */
    public function compile(array $components, array $spaces, array $identities): CompiledSchemaPlan
    {
        $compiled = new SchemaCompiler()->compile($components, $spaces, $identities);

        return new CompiledSchemaPlan(
            components: $compiled->components,
            spaces: $compiled->spaces,
            applicable: $compiled->applicable,
        );
    }

    /**
     * Derives a canonical storage identity string for a Laravel connection configuration array.
     *
     * @param  array<string, mixed>  $config
     */
    public static function connectionIdentity(string $name, array $config): string
    {
        return ConnectionIdentity::of($name, $config);
    }

    /** Creates the default live-connection {@see SchemaDdlWriter}. */
    public static function liveWriter(Connection $connection): SchemaDdlWriter
    {
        return new LiveSchemaWriter($connection);
    }

    /**
     * Builds a {@see SpaceSchema} scoped to one compiled space and component using the given DDL writer.
     */
    public function spaceSchema(
        CompiledSchemaPlan $plan,
        string $spaceId,
        string $componentId,
        SchemaDdlWriter $writer,
        string $step = '',
    ): SpaceSchema {
        $space = $plan->space($spaceId);

        if ($space === null) {
            throw new InvalidArgumentException("Unknown schema space [{$spaceId}].");
        }

        if (! $plan->applies($spaceId, $componentId) || ! isset($plan->components[$componentId])) {
            throw new InvalidArgumentException("Schema component [{$componentId}] does not apply to space [{$spaceId}].");
        }

        $sink = $writer instanceof SchemaWriter ? $writer : new DdlWriterAdapter($writer);

        return SpaceSchemaFactory::make(
            space: $space,
            component: $componentId,
            owned: $plan->components[$componentId]['tables'],
            referenceable: $plan->referenceable($componentId),
            writer: $sink,
            owners: $plan->tableOwners(),
            step: $step,
        );
    }
}
