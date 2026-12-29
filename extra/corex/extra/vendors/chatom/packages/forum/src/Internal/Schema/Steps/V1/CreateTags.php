<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Schema\Steps\V1;

use Chatom\Schema\Contracts\SchemaStep;
use Chatom\Schema\SpaceSchema;
use Illuminate\Database\Schema\Blueprint;
use Packman\Attributes\Internal;

/** Tag tree; same parent rules as categories. */
#[Internal]
final class CreateTags implements SchemaStep
{
    public function up(SpaceSchema $schema): void
    {
        $schema->create('tags', static function (Blueprint $table) use ($schema): void {
            $schema->key($table);
            $schema->reference($table, 'parent_id', nullable: true);
            $table->string('slug');
            $table->string('title');
            $table->string('type', 32)->default('facet');
            $table->boolean('is_restricted')->default(false);
            $schema->timestamps($table);

            $schema->unique($table, ['slug'], 'slug_unique');
            $schema->index($table, ['parent_id'], 'parent_id_idx');
            $schema->foreign($table, 'parent_id', 'tags', 'parent_id_fk', 'set null');
            $schema->checkIn($table, 'type', ['facet', 'topic_type', 'pseudo_category', 'workflow', 'audience']);

            if ($schema->driver() === 'pgsql') {
                $schema->check($table, 'parent_check', 'parent_id IS NULL OR parent_id <> id');
            }
        });

        CycleGuard::create($schema, 'tags');
    }

    public function down(SpaceSchema $schema): void
    {
        CycleGuard::drop($schema, 'tags');
        $schema->drop('tags');
    }
}
