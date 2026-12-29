<?php

declare(strict_types=1);

namespace Chatom\Schema\Internal\Steps\V1;

use Chatom\Schema\Contracts\SchemaStep;
use Chatom\Schema\SpaceSchema;
use Illuminate\Database\Schema\Blueprint;
use Packman\Attributes\Internal;

#[Internal]
final class CreateReactions implements SchemaStep
{
    public function up(SpaceSchema $schema): void
    {
        $schema->create('reactions', static function (Blueprint $table) use ($schema): void {
            $schema->key($table);
            $schema->reference($table, 'message_id');
            $schema->actor($table, 'actor');
            $emoji = $table->string('emoji', 64);

            if ($schema->driver() === 'mysql') {
                // Unicode collations weigh most emoji alike ('👍' = '😂'); reactions compare them byte for byte.
                $emoji->collation('utf8mb4_bin');
            }
            $schema->time($table, 'created_at');

            $schema->unique($table, ['message_id', 'actor_type', 'actor_id', 'emoji'], 'message_actor_emoji_unique');
            $schema->foreign($table, 'message_id', 'messages', 'message_id_fk');
        });
    }

    public function down(SpaceSchema $schema): void
    {
        $schema->drop('reactions');
    }
}
