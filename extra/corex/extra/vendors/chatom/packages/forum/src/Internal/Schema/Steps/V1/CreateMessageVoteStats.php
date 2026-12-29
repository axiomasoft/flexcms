<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Schema\Steps\V1;

use Chatom\Schema\Contracts\SchemaStep;
use Chatom\Schema\SpaceSchema;
use Illuminate\Database\Schema\Blueprint;
use Packman\Attributes\Internal;

#[Internal]
final class CreateMessageVoteStats implements SchemaStep
{
    public function up(SpaceSchema $schema): void
    {
        $schema->create('message_vote_stats', static function (Blueprint $table) use ($schema): void {
            $schema->reference($table, 'message_id');
            $table->primary(['message_id']);
            $schema->counter($table, 'up_count', 0);
            $schema->counter($table, 'down_count', 0);
            $table->bigInteger('score')->default(0);
            $table->double('wilson')->default(0);
            $table->double('controversy')->nullable();
            $schema->time($table, 'last_vote_at');
            $table->boolean('needs_rerank')->default(false);
            $schema->timestamps($table);

            $schema->index($table, ['wilson'], 'wilson_idx');
            $schema->foreign($table, 'message_id', 'messages', 'message_id_fk');
        });
    }

    public function down(SpaceSchema $schema): void
    {
        $schema->drop('message_vote_stats');
    }
}
