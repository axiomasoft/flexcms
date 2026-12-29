<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Schema\Steps\V1;

use Chatom\Schema\Contracts\SchemaStep;
use Chatom\Schema\SpaceSchema;
use Illuminate\Database\Schema\Blueprint;
use Packman\Attributes\Internal;

#[Internal]
final class CreateTagGroupMembers implements SchemaStep
{
    public function up(SpaceSchema $schema): void
    {
        $schema->create('tag_group_members', static function (Blueprint $table) use ($schema): void {
            $schema->reference($table, 'tag_group_id');
            $schema->reference($table, 'tag_id');
            $table->primary(['tag_group_id', 'tag_id']);

            $schema->index($table, ['tag_id'], 'tag_id_idx');
            $schema->foreign($table, 'tag_group_id', 'tag_groups', 'tag_group_id_fk');
            $schema->foreign($table, 'tag_id', 'tags', 'tag_id_fk');
        });
    }

    public function down(SpaceSchema $schema): void
    {
        $schema->drop('tag_group_members');
    }
}
