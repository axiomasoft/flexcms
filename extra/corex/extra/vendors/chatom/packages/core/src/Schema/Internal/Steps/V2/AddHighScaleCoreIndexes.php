<?php

declare(strict_types=1);

namespace Chatom\Schema\Internal\Steps\V2;

use Chatom\Schema\Contracts\SchemaStep;
use Chatom\Schema\SpaceSchema;
use Illuminate\Database\Schema\Blueprint;
use Packman\Attributes\Internal;

/** Composite indexes covering roster actor-type filtering, outbox/delivery pruning and receipt cleanup. */
#[Internal]
final class AddHighScaleCoreIndexes implements SchemaStep
{
    public function up(SpaceSchema $schema): void
    {
        $schema->alter('members', static function (Blueprint $table) use ($schema): void {
            $schema->index($table, ['channel_id', 'actor_type', 'left_at', 'id'], 'actor_type_active_idx');
        });

        $schema->alter('outbox', static function (Blueprint $table) use ($schema): void {
            $schema->index($table, ['status', 'created_at', 'id'], 'prune_idx');
        });

        $schema->alter('outbox_deliveries', static function (Blueprint $table) use ($schema): void {
            $schema->index($table, ['status', 'updated_at', 'id'], 'prune_idx');
        });

        $schema->alter('receipts', static function (Blueprint $table) use ($schema): void {
            $schema->index($table, ['state', 'retention', 'updated_at'], 'prune_idx');
            $schema->index($table, ['delivery_intent_id'], 'delivery_intent_idx');
        });
    }

    public function down(SpaceSchema $schema): void
    {
        $schema->alter('receipts', static function (Blueprint $table): void {
            $table->dropIndex($table->getTable().'_delivery_intent_idx');
            $table->dropIndex($table->getTable().'_prune_idx');
        });

        $schema->alter('outbox_deliveries', static function (Blueprint $table): void {
            $table->dropIndex($table->getTable().'_prune_idx');
        });

        $schema->alter('outbox', static function (Blueprint $table): void {
            $table->dropIndex($table->getTable().'_prune_idx');
        });

        $schema->alter('members', static function (Blueprint $table): void {
            $table->dropIndex($table->getTable().'_actor_type_active_idx');
        });
    }
}
