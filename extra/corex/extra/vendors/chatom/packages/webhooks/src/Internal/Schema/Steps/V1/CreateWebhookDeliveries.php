<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Schema\Steps\V1;

use Chatom\Schema\Contracts\SchemaStep;
use Chatom\Schema\SpaceSchema;
use Illuminate\Database\Schema\Blueprint;
use Packman\Attributes\Internal;

/** Status has no default and no CHECK: the delivery code owns the set and always writes it. */
#[Internal]
final class CreateWebhookDeliveries implements SchemaStep
{
    public function up(SpaceSchema $schema): void
    {
        $schema->create('webhook_deliveries', static function (Blueprint $table) use ($schema): void {
            $schema->key($table);
            $schema->reference($table, 'endpoint_id');
            $table->string('event_id', 64)->nullable();
            $table->string('destination_revision', 64)->nullable();
            $table->string('event', 128);
            $table->json('payload');
            $table->string('status', 24);
            $schema->counter($table, 'attempts', 0);
            $schema->time($table, 'next_retry_at');
            $table->text('last_error')->nullable();
            $table->string('lease_token', 64)->nullable();
            $schema->time($table, 'lease_expires_at');
            $table->string('failure_class', 64)->nullable();
            $schema->timestamps($table);

            $schema->unique($table, ['event_id', 'destination_revision'], 'event_destination_unique');
            $schema->index($table, ['endpoint_id'], 'endpoint_id_idx');
            $schema->index($table, ['status', 'next_retry_at'], 'status_next_retry_idx');
            $schema->index($table, ['status', 'lease_expires_at'], 'status_lease_idx');
            $schema->foreign($table, 'endpoint_id', 'webhook_endpoints', 'endpoint_id_fk');
        });
    }

    public function down(SpaceSchema $schema): void
    {
        $schema->drop('webhook_deliveries');
    }
}
