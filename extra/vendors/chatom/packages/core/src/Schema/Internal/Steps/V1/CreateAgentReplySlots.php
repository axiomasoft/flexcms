<?php

declare(strict_types=1);

namespace Chatom\Schema\Internal\Steps\V1;

use Chatom\Schema\Contracts\SchemaStep;
use Chatom\Schema\SpaceSchema;
use Illuminate\Database\Schema\Blueprint;
use Packman\Attributes\Internal;

/** Retain outcomes through the delivery redrive horizon, including dead invocations. */
#[Internal]
final class CreateAgentReplySlots implements SchemaStep
{
    public function up(SpaceSchema $schema): void
    {
        $schema->create('agent_reply_slots', static function (Blueprint $table) use ($schema): void {
            $schema->key($table);
            $table->string('originating_space', 64);
            $table->char('tenant_fingerprint', 64);
            $table->char('invocation_key', 64);
            $table->unsignedInteger('handler_version');
            $slot = $table->string('slot', 128);

            if ($schema->driver() === 'mysql') {
                $slot->collation('utf8mb4_0900_bin');
            }
            $table->string('kind', 16);
            $table->json('initial_content');
            $table->char('initial_content_hash', 64);
            // Deliberately no message FK: a purged reply must never be recreated on retry.
            $schema->reference($table, 'message_id', nullable: true);
            $schema->counter($table, 'authored_revision', default: null, nullable: true);
            $table->string('state', 16);
            $schema->time($table, 'created_at', nullable: false);
            $schema->time($table, 'updated_at', nullable: false);
            $schema->unique($table, ['invocation_key', 'handler_version', 'slot'], 'identity_unique');
            $schema->index($table, ['created_at'], 'retention_idx');
            $schema->checkIn($table, 'kind', ['send', 'draft']);
            $schema->checkIn($table, 'state', ['pending', 'committed']);
            $schema->check($table, 'version_check', 'handler_version >= 1');
        });
    }

    public function down(SpaceSchema $schema): void
    {
        $schema->drop('agent_reply_slots');
    }
}
