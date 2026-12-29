<?php

declare(strict_types=1);

namespace Chatom\Schema\Internal\Steps\V1;

use Chatom\Schema\Contracts\SchemaStep;
use Chatom\Schema\SpaceSchema;
use Illuminate\Database\Schema\Blueprint;
use Packman\Attributes\Internal;

#[Internal]
final class CreateMessages implements SchemaStep
{
    public function up(SpaceSchema $schema): void
    {
        $schema->create('messages', static function (Blueprint $table) use ($schema): void {
            $schema->key($table);
            $schema->reference($table, 'channel_id');
            $schema->counter($table, 'position', default: null);
            $table->string('position_source', 16);
            $schema->counter($table, 'revision', 1);
            $schema->actor($table, 'sender');
            $table->string('type', 64);
            $table->json('content')->nullable();
            $table->text('body')->nullable();
            $table->string('status', 16);
            $table->boolean('silent')->default(false);
            $schema->reference($table, 'reply_to_id', nullable: true);
            $schema->reference($table, 'parent_id', nullable: true);
            $schema->reference($table, 'thread_root_id', nullable: true);
            $schema->reference($table, 'quoted_message_id', nullable: true);
            $table->string('client_message_id')->nullable();
            $table->json('reaction_summary')->nullable();
            $table->json('extra_data')->nullable();
            $schema->time($table, 'edited_at');
            $schema->time($table, 'deleted_at');
            $schema->timestamps($table);

            $schema->unique($table, ['channel_id', 'position'], 'channel_position_unique');
            $schema->unique($table, ['channel_id', 'sender_type', 'sender_id', 'client_message_id'], 'channel_sender_client_unique');
            $schema->index($table, ['channel_id', 'created_at'], 'channel_created_at_idx');
            $schema->index($table, ['reply_to_id'], 'reply_to_id_idx');
            $schema->index($table, ['parent_id'], 'parent_id_idx');
            $schema->index($table, ['thread_root_id'], 'thread_root_id_idx');
            $schema->index($table, ['quoted_message_id'], 'quoted_message_id_idx');
            $schema->foreign($table, 'channel_id', 'channels', 'channel_id_fk');
            $schema->checkIn($table, 'position_source', ['commit', 'backfill']);
            $schema->checkIn($table, 'status', ['sending', 'sent', 'delivered', 'read', 'pending', 'hidden']);
        });
    }

    public function down(SpaceSchema $schema): void
    {
        $schema->drop('messages');
    }
}
