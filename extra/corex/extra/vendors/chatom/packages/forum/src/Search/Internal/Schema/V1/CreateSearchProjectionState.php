<?php

declare(strict_types=1);

namespace Chatom\Forum\Search\Internal\Schema\V1;

use Chatom\Schema\Contracts\SchemaStep;
use Chatom\Schema\SpaceSchema;
use Illuminate\Database\Schema\Blueprint;
use Packman\Attributes\Internal;

/** No message FK: source watermarks and delete tombstones must outlive removed posts. */
#[Internal]
final class CreateSearchProjectionState implements SchemaStep
{
    public function up(SpaceSchema $schema): void
    {
        $schema->create('search_projection_state', static function (Blueprint $table) use ($schema): void {
            $schema->reference($table, 'message_id');
            $table->string('destination_id', 128);
            $table->primary(['message_id', 'destination_id']);
            $schema->reference($table, 'channel_id');
            $schema->counter($table, 'generation', 1);
            $schema->counter($table, 'revision');
            $table->string('content_hash', 64)->nullable();
            $table->string('kind', 16)->default('delete');
            $table->uuid('source_id')->nullable();
        });
    }

    public function down(SpaceSchema $schema): void
    {
        $schema->drop('search_projection_state');
    }
}
