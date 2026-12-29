<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Schema\Steps\V1;

use Chatom\Schema\Contracts\SchemaStep;
use Chatom\Schema\SpaceSchema;
use Illuminate\Database\Schema\Blueprint;
use Packman\Attributes\Internal;

#[Internal]
final class CreateTagGroups implements SchemaStep
{
    public function up(SpaceSchema $schema): void
    {
        $schema->create('tag_groups', static function (Blueprint $table) use ($schema): void {
            $schema->key($table);
            $table->string('name');
            $schema->reference($table, 'parent_tag_id', nullable: true);
            $schema->timestamps($table);

            $schema->index($table, ['parent_tag_id'], 'parent_tag_id_idx');
            $schema->foreign($table, 'parent_tag_id', 'tags', 'parent_tag_id_fk', 'set null');
        });
    }

    public function down(SpaceSchema $schema): void
    {
        $schema->drop('tag_groups');
    }
}
