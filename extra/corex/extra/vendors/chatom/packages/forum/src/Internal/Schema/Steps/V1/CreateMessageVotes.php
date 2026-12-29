<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Schema\Steps\V1;

use Chatom\Schema\Contracts\SchemaStep;
use Chatom\Schema\SpaceSchema;
use Illuminate\Database\Schema\Blueprint;
use Packman\Attributes\Internal;

#[Internal]
final class CreateMessageVotes implements SchemaStep
{
    public function up(SpaceSchema $schema): void
    {
        $schema->create('message_votes', static function (Blueprint $table) use ($schema): void {
            $schema->reference($table, 'message_id');
            $schema->actor($table, 'member');
            $table->smallInteger('vote');
            $schema->timestamps($table);
            $table->primary(['message_id', 'member_type', 'member_id']);

            $schema->index($table, ['member_type', 'member_id', 'message_id'], 'member_message_idx');
            $schema->foreign($table, 'message_id', 'messages', 'message_id_fk');
            $schema->check($table, 'vote_check', 'vote IN (-1, 1)');
        });
    }

    public function down(SpaceSchema $schema): void
    {
        $schema->drop('message_votes');
    }
}
