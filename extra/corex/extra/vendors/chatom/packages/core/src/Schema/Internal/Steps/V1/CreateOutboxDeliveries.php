<?php

declare(strict_types=1);

namespace Chatom\Schema\Internal\Steps\V1;

use Chatom\Schema\Contracts\SchemaStep;
use Chatom\Schema\SpaceSchema;
use Illuminate\Database\Schema\Blueprint;
use Packman\Attributes\Internal;

/** The delivery ledger is independent of the existing event ledger and destination-owned ledgers. */
#[Internal]
final class CreateOutboxDeliveries implements SchemaStep
{
    public function up(SpaceSchema $schema): void
    {
        $schema->create('outbox_deliveries', static function (Blueprint $table) use ($schema): void {
            $schema->key($table);
            $table->uuid('delivery_id');
            foreach (['source_kind' => 16, 'source_id' => 64, 'consumer_key' => 128, 'destination_key' => 191, 'originating_space' => 64] as $name => $length) {
                $column = $table->string($name, $length);

                if ($schema->driver() === 'mysql') {
                    $column->collation('utf8mb4_0900_bin');
                }
            }
            // Provenance only: payload is self-contained, and audit sources need no event.
            $table->string('source_event_id', 64)->nullable();
            $table->unsignedInteger('handler_version');
            $table->json('payload');
            $table->json('scope');
            $table->char('content_hash', 64);
            $table->json('progress')->nullable();
            $table->string('status', 24);
            $schema->time($table, 'cancel_requested_at');
            $table->string('cancel_reason', 128)->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $schema->time($table, 'available_at', nullable: false);
            $table->uuid('lease_token')->nullable();
            $schema->time($table, 'leased_until');
            $table->string('last_error_code', 128)->nullable();
            $table->string('last_error_summary', 1024)->nullable();
            $schema->time($table, 'completed_at');
            $schema->time($table, 'created_at', nullable: false);
            $schema->time($table, 'updated_at', nullable: false);

            $schema->unique($table, ['delivery_id'], 'delivery_id_unique');
            $schema->unique($table, ['source_kind', 'source_id', 'consumer_key', 'destination_key'], 'identity_unique');
            $schema->index($table, ['status', 'available_at', 'id'], 'available_idx');
            $schema->index($table, ['status', 'leased_until', 'id'], 'lease_idx');
            $schema->index($table, ['source_kind', 'source_id'], 'source_idx');
            $schema->checkIn($table, 'source_kind', ['event', 'audit']);
            $schema->checkIn($table, 'status', ['pending', 'leased', 'succeeded', 'cancelled', 'dead']);
            $schema->check($table, 'version_check', 'handler_version >= 1');
        });
    }

    public function down(SpaceSchema $schema): void
    {
        $schema->drop('outbox_deliveries');
    }
}
