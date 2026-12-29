<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Schema\Steps\V1;

use Chatom\Schema\Contracts\SchemaStep;
use Chatom\Schema\SpaceSchema;
use Illuminate\Database\Schema\Blueprint;
use Packman\Attributes\Internal;

/**
 * `space` is the space whose events the endpoint subscribes to (data, set by the writer), not a discriminator.
 * `events`, `data_allowlist` and `scope_allowlist` are JSON because the fan-out filters them in PHP after loading
 * the space's endpoints; no query filters, orders or joins on them.
 */
#[Internal]
final class CreateWebhookEndpoints implements SchemaStep
{
    public function up(SpaceSchema $schema): void
    {
        $schema->create('webhook_endpoints', static function (Blueprint $table) use ($schema): void {
            $schema->key($table);
            $table->string('url', 2048);
            $table->json('events');
            $table->json('data_allowlist')->nullable();
            $table->text('signing_secret');
            $table->text('previous_signing_secret')->nullable();
            $schema->counter($table, 'secret_version', 1);
            $schema->counter($table, 'previous_secret_version', default: null, nullable: true);
            $schema->time($table, 'previous_secret_expires_at');
            $table->boolean('is_active')->default(true);
            $schema->counter($table, 'revision', 1);
            $table->string('space', 64);
            $table->string('storage_connection', 64)->nullable();
            $table->string('delivery_scope', 24)->default('storage');
            $table->json('scope_allowlist')->nullable();
            $table->boolean('allow_cross_scope')->default(false);
            $table->string('egress_profile', 64)->nullable();
            $schema->time($table, 'revoked_at');
            $schema->time($table, 'last_triggered_at');
            $schema->counter($table, 'failure_count', 0);
            $schema->timestamps($table);

            $schema->checkIn($table, 'delivery_scope', ['storage', 'space', 'trusted_global']);
        });
    }

    public function down(SpaceSchema $schema): void
    {
        $schema->drop('webhook_endpoints');
    }
}
