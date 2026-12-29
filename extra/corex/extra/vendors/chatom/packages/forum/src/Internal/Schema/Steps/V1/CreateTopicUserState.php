<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Schema\Steps\V1;

use Chatom\Schema\Contracts\SchemaStep;
use Chatom\Schema\SpaceSchema;
use Illuminate\Database\Schema\Blueprint;
use Packman\Attributes\Internal;

#[Internal]
final class CreateTopicUserState implements SchemaStep
{
    public function up(SpaceSchema $schema): void
    {
        $schema->create('topic_user_state', static function (Blueprint $table) use ($schema): void {
            $schema->actor($table, 'member');
            $schema->reference($table, 'channel_id');
            $schema->counter($table, 'last_seen_post_number', 0);
            $schema->time($table, 'last_read_at');
            $table->string('notification_level', 16)->default('normal');
            $schema->timestamps($table);
            $table->primary(['member_type', 'member_id', 'channel_id']);

            $schema->index($table, ['channel_id'], 'channel_id_idx');
            $schema->foreign($table, 'channel_id', 'channels', 'channel_id_fk');
        });
    }

    public function down(SpaceSchema $schema): void
    {
        $schema->drop('topic_user_state');
    }
}
