<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Schema\Steps\V1;

use Chatom\Schema\Contracts\SchemaStep;
use Chatom\Schema\SpaceSchema;
use Illuminate\Database\Schema\Blueprint;
use Packman\Attributes\Internal;

#[Internal]
final class CreateSubscriptions implements SchemaStep
{
    public function up(SpaceSchema $schema): void
    {
        $schema->create('subscriptions', static function (Blueprint $table) use ($schema): void {
            $schema->key($table);
            $schema->actor($table, 'member');
            $targetType = $table->string('target_type', 32);
            $targetId = $table->string('target_id', 64);

            if ($schema->driver() === 'mysql') {
                $targetType->collation('utf8mb4_0900_bin');
                $targetId->collation('utf8mb4_0900_bin');
            }
            $table->string('level', 16)->default('normal');
            $schema->timestamps($table);

            $schema->unique($table, ['member_type', 'member_id', 'target_type', 'target_id'], 'member_target_unique');
            $schema->index($table, ['target_type', 'target_id'], 'target_idx');
            $schema->checkIn($table, 'target_type', ['topic', 'category', 'tag']);
            $schema->checkIn($table, 'level', ['muted', 'normal', 'tracking', 'watching']);
        });
    }

    public function down(SpaceSchema $schema): void
    {
        $schema->drop('subscriptions');
    }
}
