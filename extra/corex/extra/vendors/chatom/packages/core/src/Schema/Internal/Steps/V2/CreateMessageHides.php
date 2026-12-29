<?php

declare(strict_types=1);

namespace Chatom\Schema\Internal\Steps\V2;

use Chatom\Schema\Contracts\SchemaStep;
use Chatom\Schema\SpaceSchema;
use Illuminate\Database\Schema\Blueprint;
use Packman\Attributes\Internal;

/** Private deletion never changes the shared message or its revision. */
#[Internal]
final class CreateMessageHides implements SchemaStep
{
    public function up(SpaceSchema $schema): void
    {
        $schema->create('message_hides', static function (Blueprint $table) use ($schema): void {
            $schema->reference($table, 'message_id');
            $schema->actor($table, 'actor');
            $schema->time($table, 'created_at', nullable: false);
            $schema->unique($table, ['message_id', 'actor_type', 'actor_id'], 'message_actor_unique');
            $schema->foreign($table, 'message_id', 'messages', 'message_id_fk');
        });
    }

    public function down(SpaceSchema $schema): void
    {
        $schema->drop('message_hides');
    }
}
