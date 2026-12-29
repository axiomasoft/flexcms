<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Schema\Steps\V1;

use Chatom\Schema\Contracts\SchemaStep;
use Chatom\Schema\SpaceSchema;
use Illuminate\Database\Schema\Blueprint;
use Packman\Attributes\Internal;

#[Internal]
final class CreateFlags implements SchemaStep
{
    public function up(SpaceSchema $schema): void
    {
        $schema->create('flags', static function (Blueprint $table) use ($schema): void {
            $schema->key($table);
            $schema->reference($table, 'message_id');
            $schema->actor($table, 'flagger_member');
            $table->string('reason');
            $schema->time($table, 'resolved_at');
            $schema->actor($table, 'resolved_by_member', nullable: true);
            $schema->timestamps($table);

            $schema->unique($table, ['message_id', 'flagger_member_type', 'flagger_member_id'], 'message_flagger_unique');
            $schema->index($table, ['message_id', 'resolved_at'], 'message_resolved_idx');
            $schema->foreign($table, 'message_id', 'messages', 'message_id_fk');
        });
    }

    public function down(SpaceSchema $schema): void
    {
        $schema->drop('flags');
    }
}
