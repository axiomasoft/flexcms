<?php

declare(strict_types=1);

namespace Chatom\Schema\Internal\Steps\V1;

use Chatom\Schema\Contracts\SchemaStep;
use Chatom\Schema\SpaceSchema;
use Illuminate\Database\Schema\Blueprint;
use Packman\Attributes\Internal;

/**
 * Idempotency receipts. The receipt store recognises a duplicate by the violated constraint's name, which is
 * SpaceSchema::name('receipts', 'receipt_key') — the store derives it the same way. On MySQL the key columns use a
 * case- and pad-insensitive collation, so the constraint covers a stored SHA-256 of the length-framed key instead:
 * 'Case', 'case' and 'case ' stay distinct receipts, as on PostgreSQL and SQLite. The store filters by the original
 * columns and the digest together.
 */
#[Internal]
final class CreateReceipts implements SchemaStep
{
    private const array KEY_COLUMNS = ['actor_type', 'actor_id', 'operation', 'target_key', 'client_key'];

    public function up(SpaceSchema $schema): void
    {
        $schema->create('receipts', static function (Blueprint $table) use ($schema): void {
            $schema->actor($table, 'actor');
            $table->string('operation', 64);
            $table->string('target_key');
            $table->string('client_key');

            if ($schema->driver() === 'mysql') {
                $parts = array_map(
                    // LENGTH counts bytes on MySQL, as strlen() in the store; the catalog reports OCTET_LENGTH as LENGTH.
                    static fn (string $column): string => "LENGTH(`{$column}`), ':', `{$column}`",
                    self::KEY_COLUMNS,
                );
                $table->binary('receipt_key_hash', length: 32, fixed: true)
                    ->storedAs('UNHEX(SHA2(CONCAT('.implode(', ', $parts).'), 256))')
                    ->nullable(false);
            }
            $table->unsignedTinyInteger('fingerprint_version');
            $table->char('fingerprint', 64);
            $table->string('state', 16);
            $table->string('outcome', 16)->nullable();
            $table->string('resource_type', 64)->nullable();
            $table->string('resource_id', 64)->nullable();
            $table->string('delivery_intent_id', 64)->nullable();
            $table->string('retention', 24);
            $schema->counter($table, 'attempt', default: null);
            $schema->timestamps($table);

            $schema->unique($table, $schema->driver() === 'mysql' ? ['receipt_key_hash'] : self::KEY_COLUMNS, 'receipt_key');
            $schema->checkIn($table, 'state', ['in_flight', 'committed', 'rolled_back']);
            $schema->checkIn($table, 'outcome', ['created', 'unchanged']);
            $schema->checkIn($table, 'retention', ['active', 'resource_deleted', 'resource_purged']);
        });
    }

    public function down(SpaceSchema $schema): void
    {
        $schema->drop('receipts');
    }
}
