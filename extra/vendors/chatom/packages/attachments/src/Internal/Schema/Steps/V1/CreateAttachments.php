<?php

declare(strict_types=1);

namespace Chatom\Attachments\Internal\Schema\Steps\V1;

use Chatom\Schema\Contracts\SchemaStep;
use Chatom\Schema\SpaceSchema;
use Illuminate\Database\Schema\Blueprint;
use Packman\Attributes\Internal;

/**
 * A staged upload knows its channel and uploader before it has a message; channel_id is a real reference of the space
 * (strategy-typed, foreign key) and the uploader an actor pair. size_bytes is 64-bit: the configurable maximum
 * attachment size reaches 10 GiB, beyond a 32-bit column.
 */
#[Internal]
final class CreateAttachments implements SchemaStep
{
    public function up(SpaceSchema $schema): void
    {
        $schema->create('attachments', static function (Blueprint $table) use ($schema): void {
            $schema->key($table);
            $schema->reference($table, 'message_id', nullable: true);
            $schema->reference($table, 'channel_id', nullable: true);
            $schema->actor($table, 'actor', nullable: true);
            $table->string('type', 32);
            $table->string('url', 2048);
            $schema->counter($table, 'size_bytes', default: null);
            $table->string('name')->nullable();
            $table->json('meta')->nullable();
            $table->string('state', 16)->default('finalized');
            $table->string('storage_key', 1024)->nullable();
            $table->string('storage_driver', 64)->nullable();
            $schema->timestamps($table);

            $schema->index($table, ['message_id'], 'message_id_idx');
            $schema->index($table, ['channel_id'], 'channel_id_idx');
            $schema->index($table, ['state', 'created_at'], 'state_created_at_idx');
            $schema->foreign($table, 'message_id', 'messages', 'message_id_fk');
            $schema->foreign($table, 'channel_id', 'channels', 'channel_id_fk');
            $schema->checkIn($table, 'state', ['staging', 'validated', 'finalized', 'failed', 'deleted']);
        });
    }

    public function down(SpaceSchema $schema): void
    {
        $schema->drop('attachments');
    }
}
