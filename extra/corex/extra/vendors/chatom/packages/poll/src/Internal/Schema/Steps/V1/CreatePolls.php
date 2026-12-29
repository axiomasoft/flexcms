<?php

declare(strict_types=1);

namespace Chatom\Poll\Internal\Schema\Steps\V1;

use Chatom\Schema\Contracts\SchemaStep;
use Chatom\Schema\SpaceSchema;
use Illuminate\Database\Schema\Blueprint;
use Packman\Attributes\Internal;

/**
 * State of each poll node instance. Per space, so the foreign key to the space's messages is real on every driver
 * (the shared table of 0.5 had to drop it on PostgreSQL).
 */
#[Internal]
final class CreatePolls implements SchemaStep
{
    public function up(SpaceSchema $schema): void
    {
        $schema->create('polls', static function (Blueprint $table) use ($schema): void {
            $schema->key($table);
            $schema->reference($table, 'message_id');
            $table->string('instance_id', 64);
            $table->smallInteger('version')->default(1);
            $table->json('data')->nullable();
            $table->string('source_type', 64)->nullable();
            $table->string('source_id', 64)->nullable();
            $schema->timestamps($table);

            $schema->unique($table, ['message_id', 'instance_id'], 'message_instance_unique');
            $schema->index($table, ['instance_id'], 'instance_id_idx');
            $schema->index($table, ['source_type', 'source_id'], 'source_idx');
            $schema->foreign($table, 'message_id', 'messages', 'message_id_fk');
        });
    }

    public function down(SpaceSchema $schema): void
    {
        $schema->drop('polls');
    }
}
