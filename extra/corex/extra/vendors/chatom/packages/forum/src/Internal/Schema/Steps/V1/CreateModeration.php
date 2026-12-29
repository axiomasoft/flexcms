<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Schema\Steps\V1;

use Chatom\Schema\Contracts\SchemaStep;
use Chatom\Schema\SpaceSchema;
use Illuminate\Database\Schema\Blueprint;
use Packman\Attributes\Internal;

#[Internal]
final class CreateModeration implements SchemaStep
{
    public function up(SpaceSchema $schema): void
    {
        $schema->create('moderation', static function (Blueprint $table) use ($schema): void {
            $schema->key($table);
            $schema->reference($table, 'message_id');
            $table->string('action', 32);
            $table->string('reason_code', 64)->nullable();
            $table->text('note')->nullable();
            $schema->actor($table, 'actor');
            $table->string('prev_status', 16)->nullable();
            $table->string('new_status', 16)->nullable();
            $schema->time($table, 'created_at');

            $schema->index($table, ['message_id', 'created_at'], 'message_created_idx');
            $schema->foreign($table, 'message_id', 'messages', 'message_id_fk');
        });
    }

    public function down(SpaceSchema $schema): void
    {
        $schema->drop('moderation');
    }
}
