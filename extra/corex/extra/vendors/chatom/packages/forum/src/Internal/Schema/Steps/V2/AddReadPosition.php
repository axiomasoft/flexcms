<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Schema\Steps\V2;

use Chatom\Schema\Contracts\SchemaStep;
use Chatom\Schema\SpaceSchema;
use Illuminate\Database\Schema\Blueprint;
use Packman\Attributes\Internal;

/** Visible ordinals move when posts are hidden; created-at/id cursors do not. */
#[Internal]
final class AddReadPosition implements SchemaStep
{
    public function up(SpaceSchema $schema): void
    {
        $schema->alter('topic_user_state', static function (Blueprint $table) use ($schema): void {
            $schema->reference($table, 'last_seen_message_id', nullable: true);
            $schema->time($table, 'last_seen_created_at');
        });
    }

    public function down(SpaceSchema $schema): void
    {
        $schema->alter('topic_user_state', static function (Blueprint $table): void {
            $table->dropColumn(['last_seen_message_id', 'last_seen_created_at']);
        });
    }
}
