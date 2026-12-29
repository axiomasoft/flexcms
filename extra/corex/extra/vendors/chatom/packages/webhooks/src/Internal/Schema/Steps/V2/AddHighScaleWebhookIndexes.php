<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Schema\Steps\V2;

use Chatom\Schema\Contracts\SchemaStep;
use Chatom\Schema\SpaceSchema;
use Illuminate\Database\Schema\Blueprint;
use Packman\Attributes\Internal;

/** Composite indexes covering active space endpoint lookup, endpoint delivery history and pruner sweeps. */
#[Internal]
final class AddHighScaleWebhookIndexes implements SchemaStep
{
    public function up(SpaceSchema $schema): void
    {
        $schema->alter('webhook_endpoints', static function (Blueprint $table) use ($schema): void {
            $schema->index($table, ['space', 'is_active', 'revoked_at'], 'space_active_idx');
        });

        $schema->alter('webhook_deliveries', static function (Blueprint $table) use ($schema): void {
            $schema->index($table, ['status', 'created_at', 'id'], 'prune_idx');
            $schema->index($table, ['endpoint_id', 'status', 'created_at'], 'endpoint_status_idx');
        });
    }

    public function down(SpaceSchema $schema): void
    {
        $schema->alter('webhook_deliveries', static function (Blueprint $table) use ($schema): void {
            $table->dropIndex($schema->name('webhook_deliveries', 'endpoint_status_idx'));
            $table->dropIndex($schema->name('webhook_deliveries', 'prune_idx'));
        });

        $schema->alter('webhook_endpoints', static function (Blueprint $table) use ($schema): void {
            $table->dropIndex($schema->name('webhook_endpoints', 'space_active_idx'));
        });
    }
}
