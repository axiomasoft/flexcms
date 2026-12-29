<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Schema\Steps\V1;

use Chatom\Schema\Contracts\SchemaStep;
use Chatom\Schema\SpaceSchema;
use Illuminate\Database\Schema\Blueprint;
use Packman\Attributes\Internal;

#[Internal]
final class CreateMemberTrust implements SchemaStep
{
    public function up(SpaceSchema $schema): void
    {
        $schema->create('member_trust', static function (Blueprint $table) use ($schema): void {
            $schema->actor($table, 'member');
            $table->primary(['member_type', 'member_id']);
            $table->smallInteger('level')->default(0);
            $schema->counter($table, 'posts_read', 0);
            $schema->counter($table, 'replies', 0);
            $schema->counter($table, 'likes_received', 0);
            $schema->time($table, 'last_recalc_at');
            $schema->timestamps($table);
        });
    }

    public function down(SpaceSchema $schema): void
    {
        $schema->drop('member_trust');
    }
}
