<?php

declare(strict_types=1);

namespace Chatom\Schema\Internal\Steps\V1;

use Chatom\Schema\Contracts\SchemaStep;
use Chatom\Schema\SpaceSchema;
use Illuminate\Database\Schema\Blueprint;
use Packman\Attributes\Internal;

#[Internal]
final class CreateAgentReplyChanges implements SchemaStep
{
    public function up(SpaceSchema $schema): void
    {
        $schema->create('agent_reply_changes', static function (Blueprint $table) use ($schema): void {
            $schema->key($table);
            $schema->reference($table, 'slot_id');
            $key = $table->string('change_key', 128);

            if ($schema->driver() === 'mysql') {
                $key->collation('utf8mb4_0900_bin');
            }
            $table->json('content');
            $table->char('content_hash', 64);
            $schema->counter($table, 'expected_revision', default: null);
            $schema->counter($table, 'result_revision', default: null, nullable: true);
            $table->string('state', 16);
            $schema->time($table, 'created_at', nullable: false);
            $schema->time($table, 'updated_at', nullable: false);
            $schema->unique($table, ['slot_id', 'change_key'], 'identity_unique');
            $schema->foreign($table, 'slot_id', 'agent_reply_slots', 'slot_id_fk', onDelete: 'restrict');
            $schema->checkIn($table, 'state', ['pending', 'committed']);
        });
    }

    public function down(SpaceSchema $schema): void
    {
        $schema->drop('agent_reply_changes');
    }
}
