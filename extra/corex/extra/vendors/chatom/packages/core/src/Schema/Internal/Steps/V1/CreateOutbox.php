<?php

declare(strict_types=1);

namespace Chatom\Schema\Internal\Steps\V1;

use Chatom\Schema\Contracts\SchemaStep;
use Chatom\Schema\SpaceSchema;
use Illuminate\Database\Schema\Blueprint;
use Packman\Attributes\Internal;

/**
 * Transactional outbox of the space, on the space connection. `space` is data — the id of the space that emitted the
 * event (an alias writes its own id into its owner's outbox) — not a discriminator. Status has no default and no CHECK:
 * the writer always sets it and the set is owned by the outbox code, not by a PHP enum.
 */
#[Internal]
final class CreateOutbox implements SchemaStep
{
    public function up(SpaceSchema $schema): void
    {
        $schema->create('outbox', static function (Blueprint $table) use ($schema): void {
            $schema->key($table);
            $table->string('event_id', 64);
            $table->string('space', 64);
            $table->string('topic')->nullable();
            $table->string('event', 128);
            $table->json('payload');
            $schema->time($table, 'available_at', nullable: false);
            $schema->time($table, 'dispatched_at');
            $schema->counter($table, 'attempts', 0);
            $table->string('status', 24);
            $schema->timestamps($table);

            $schema->unique($table, ['event_id'], 'event_id_unique');
            $schema->index($table, ['status', 'available_at'], 'status_available_at_idx');
        });
    }

    public function down(SpaceSchema $schema): void
    {
        $schema->drop('outbox');
    }
}
