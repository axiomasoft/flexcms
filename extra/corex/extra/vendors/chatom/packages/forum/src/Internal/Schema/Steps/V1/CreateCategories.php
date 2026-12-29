<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Schema\Steps\V1;

use Chatom\Schema\Contracts\SchemaStep;
use Chatom\Schema\SpaceSchema;
use Illuminate\Database\Schema\Blueprint;
use Packman\Attributes\Internal;

/**
 * Category tree. A category cannot be its own parent (CHECK, PostgreSQL only: MySQL forbids CHECK on a column used by
 * a foreign-key action) and, on PostgreSQL, a trigger rejects parents that would close a cycle.
 */
#[Internal]
final class CreateCategories implements SchemaStep
{
    public function up(SpaceSchema $schema): void
    {
        $schema->create('categories', static function (Blueprint $table) use ($schema): void {
            $schema->key($table);
            $schema->reference($table, 'parent_id', nullable: true);
            $table->string('slug');
            $table->string('title');
            $table->integer('position')->default(0);
            $table->json('config')->nullable();
            $schema->timestamps($table);

            $schema->unique($table, ['slug'], 'slug_unique');
            $schema->index($table, ['parent_id'], 'parent_id_idx');
            $schema->foreign($table, 'parent_id', 'categories', 'parent_id_fk', 'set null');

            if ($schema->driver() === 'pgsql') {
                $schema->check($table, 'parent_check', 'parent_id IS NULL OR parent_id <> id');
            }
        });

        CycleGuard::create($schema, 'categories');
    }

    public function down(SpaceSchema $schema): void
    {
        CycleGuard::drop($schema, 'categories');
        $schema->drop('categories');
    }
}
