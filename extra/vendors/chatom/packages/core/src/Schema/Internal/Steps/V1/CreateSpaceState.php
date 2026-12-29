<?php

declare(strict_types=1);

namespace Chatom\Schema\Internal\Steps\V1;

use Chatom\Schema\Contracts\SchemaStep;
use Chatom\Schema\SpaceSchema;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Packman\Attributes\Internal;

/** One row per space: the storage decisions frozen at its first migrate (id strategy, prefix, overrides). */
#[Internal]
final class CreateSpaceState implements SchemaStep
{
    public function up(SpaceSchema $schema): void
    {
        $schema->create('space_state', static function (Blueprint $table) use ($schema): void {
            $table->string('space', 64);
            $table->primary(['space']);
            $table->string('id_strategy', 16);
            $table->string('table_prefix', 63);
            $table->json('table_map')->nullable();
            $table->char('fingerprint', 64);
            $schema->timestamps($table);
        });

        $row = $schema->stateRow();
        $table = $schema->table('space_state');
        $schema->backfill(static function (Connection $database) use ($row, $table): void {
            $now = new DateTimeImmutable('now', new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            $database->table($table)->insert([...$row, 'created_at' => $now, 'updated_at' => $now]);
        });
    }

    public function down(SpaceSchema $schema): void
    {
        $schema->drop('space_state');
    }
}
