<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Schema\Steps\V1;

use Chatom\Schema\Contracts\SchemaStep;
use Chatom\Schema\SpaceSchema;
use Illuminate\Database\Schema\Blueprint;
use Packman\Attributes\Internal;

#[Internal]
final class CreateTopicTags implements SchemaStep
{
    public function up(SpaceSchema $schema): void
    {
        $schema->create('topic_tags', static function (Blueprint $table) use ($schema): void {
            $schema->reference($table, 'channel_id');
            $schema->reference($table, 'tag_id');
            $table->primary(['channel_id', 'tag_id']);

            $schema->index($table, ['tag_id'], 'tag_id_idx');
            $schema->foreign($table, 'channel_id', 'topics', 'channel_id_fk', 'cascade', 'channel_id');
            $schema->foreign($table, 'tag_id', 'tags', 'tag_id_fk');
        });
    }

    public function down(SpaceSchema $schema): void
    {
        $schema->drop('topic_tags');
    }
}
