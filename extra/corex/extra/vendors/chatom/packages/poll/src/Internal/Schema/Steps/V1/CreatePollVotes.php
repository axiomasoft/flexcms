<?php

declare(strict_types=1);

namespace Chatom\Poll\Internal\Schema\Steps\V1;

use Chatom\Schema\Contracts\SchemaStep;
use Chatom\Schema\SpaceSchema;
use Illuminate\Database\Schema\Blueprint;
use Packman\Attributes\Internal;

#[Internal]
final class CreatePollVotes implements SchemaStep
{
    public function up(SpaceSchema $schema): void
    {
        $schema->create('poll_votes', static function (Blueprint $table) use ($schema): void {
            $schema->key($table);
            $schema->reference($table, 'poll_instance_id');
            $schema->actor($table, 'actor');
            $table->string('option_id', 64);
            $schema->time($table, 'created_at');

            $schema->unique($table, ['poll_instance_id', 'actor_type', 'actor_id', 'option_id'], 'instance_actor_option_unique');
            $schema->index($table, ['poll_instance_id', 'option_id'], 'instance_option_idx');
            $schema->foreign($table, 'poll_instance_id', 'polls', 'poll_instance_id_fk');
            $schema->check($table, 'option_id_check', "option_id <> ''");
        });
    }

    public function down(SpaceSchema $schema): void
    {
        $schema->drop('poll_votes');
    }
}
