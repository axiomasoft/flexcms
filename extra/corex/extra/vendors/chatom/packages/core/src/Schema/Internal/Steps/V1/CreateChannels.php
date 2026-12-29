<?php

declare(strict_types=1);

namespace Chatom\Schema\Internal\Steps\V1;

use Chatom\Schema\Contracts\SchemaStep;
use Chatom\Schema\SpaceSchema;
use Illuminate\Database\Schema\Blueprint;
use Packman\Attributes\Internal;

#[Internal]
final class CreateChannels implements SchemaStep
{
    public function up(SpaceSchema $schema): void
    {
        $schema->create('channels', static function (Blueprint $table) use ($schema): void {
            $schema->key($table);
            $table->string('type', 64);
            $table->string('name')->nullable();
            $table->string('title')->nullable();
            $table->text('description')->nullable();
            $table->string('avatar_url', 2048)->nullable();
            $schema->actor($table, 'created_by');
            $table->json('settings')->nullable();
            $table->json('extra_data')->nullable();
            $table->boolean('frozen')->default(false);
            $schema->counter($table, 'revision', 1);
            $schema->counter($table, 'next_message_position', 0);
            $schema->reference($table, 'last_message_id', nullable: true);
            $schema->time($table, 'last_message_at');
            $schema->counter($table, 'member_count', 0);
            $schema->time($table, 'archived_at');
            $schema->time($table, 'locked_at');
            $schema->time($table, 'deleted_at');
            $schema->timestamps($table);

            $schema->index($table, ['type'], 'type_idx');
            $schema->index($table, ['last_message_at'], 'last_message_at_idx');
            $schema->index($table, ['last_message_id'], 'last_message_id_idx');
        });
    }

    public function down(SpaceSchema $schema): void
    {
        $schema->drop('channels');
    }
}
