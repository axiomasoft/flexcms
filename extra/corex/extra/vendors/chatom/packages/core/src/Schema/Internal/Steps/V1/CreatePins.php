<?php

declare(strict_types=1);

namespace Chatom\Schema\Internal\Steps\V1;

use Chatom\Schema\Contracts\SchemaStep;
use Chatom\Schema\SpaceSchema;
use Illuminate\Database\Schema\Blueprint;
use Packman\Attributes\Internal;

#[Internal]
final class CreatePins implements SchemaStep
{
    public function up(SpaceSchema $schema): void
    {
        $schema->create('pins', static function (Blueprint $table) use ($schema): void {
            $schema->key($table);
            $schema->reference($table, 'channel_id');
            $schema->reference($table, 'message_id');
            $schema->actor($table, 'pinned_by');
            $schema->time($table, 'pinned_at', nullable: false);

            $schema->unique($table, ['channel_id', 'message_id'], 'channel_message_unique');
            $schema->index($table, ['message_id'], 'message_id_idx');
            $schema->foreign($table, 'channel_id', 'channels', 'channel_id_fk');
            $schema->foreign($table, 'message_id', 'messages', 'message_id_fk');
        });
    }

    public function down(SpaceSchema $schema): void
    {
        $schema->drop('pins');
    }
}
