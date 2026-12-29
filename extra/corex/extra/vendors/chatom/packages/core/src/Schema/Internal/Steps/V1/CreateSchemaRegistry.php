<?php

declare(strict_types=1);

namespace Chatom\Schema\Internal\Steps\V1;

use Chatom\Schema\Contracts\SchemaStep;
use Chatom\Schema\SpaceSchema;
use Illuminate\Database\Schema\Blueprint;
use Packman\Attributes\Internal;

/**
 * One row per applied (space × component × step) migration, with the facts a migration name cannot give back: the
 * original space id, its connection, the component and step ids, the component's dependencies and tables.
 */
#[Internal]
final class CreateSchemaRegistry implements SchemaStep
{
    public function up(SpaceSchema $schema): void
    {
        $schema->create('schema_registry', static function (Blueprint $table) use ($schema): void {
            $table->string('migration', 255);
            $table->primary(['migration']);
            $table->string('space', 64);
            $table->string('connection', 64);
            $table->string('component', 24);
            $table->string('step', 255);
            $table->json('depends_on');
            $table->json('tables');
            $schema->time($table, 'applied_at', nullable: false);

            $schema->index($table, ['space', 'component'], 'space_component_idx');
        });
    }

    public function down(SpaceSchema $schema): void
    {
        $schema->drop('schema_registry');
    }
}
