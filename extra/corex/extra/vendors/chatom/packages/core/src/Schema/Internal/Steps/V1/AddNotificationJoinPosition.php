<?php

declare(strict_types=1);

namespace Chatom\Schema\Internal\Steps\V1;

use Chatom\Schema\Contracts\SchemaStep;
use Chatom\Schema\SpaceSchema;
use Illuminate\Database\Schema\Blueprint;
use Packman\Attributes\Internal;

#[Internal]
final class AddNotificationJoinPosition implements SchemaStep
{
    public function up(SpaceSchema $schema): void
    {
        $schema->alter('members', static function (Blueprint $table) use ($schema): void {
            $schema->counter($table, 'notification_join_position', default: 0);
        });
    }

    public function down(SpaceSchema $schema): void
    {
        $schema->alter('members', static function (Blueprint $table): void {
            $table->dropColumn('notification_join_position');
        });
    }
}
