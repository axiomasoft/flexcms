<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Schema\Steps\V1;

use Chatom\Schema\Contracts\SchemaStep;
use Chatom\Schema\SpaceSchema;
use Illuminate\Database\Schema\Blueprint;
use Packman\Attributes\Internal;

/**
 * Search projection of forum posts. PostgreSQL adds a stored tsvector over body_text ('simple' configuration:
 * deterministic, language-agnostic) with a GIN index; other drivers match body_text with LIKE.
 */
#[Internal]
final class CreateSearchDocument implements SchemaStep
{
    public function up(SpaceSchema $schema): void
    {
        $schema->create('search_document', static function (Blueprint $table) use ($schema): void {
            $schema->reference($table, 'message_id');
            $table->primary(['message_id']);
            $schema->reference($table, 'channel_id');
            $schema->reference($table, 'category_id', nullable: true);
            $schema->actor($table, 'author');
            $table->text('body_text');
            $schema->time($table, 'created_at');

            $schema->index($table, ['channel_id', 'created_at', 'message_id'], 'recent_idx');
            $schema->index($table, ['category_id'], 'category_idx');
            $schema->index($table, ['author_type', 'author_id'], 'author_idx');
            $schema->foreign($table, 'message_id', 'messages', 'message_id_fk');

            if ($schema->driver() === 'pgsql') {
                $table->tsvector('search_vector')->storedAs("to_tsvector('simple', coalesce(body_text, ''))");
                $schema->index($table, ['search_vector'], 'search_vector_idx', 'gin');
            }
        });
    }

    public function down(SpaceSchema $schema): void
    {
        $schema->drop('search_document');
    }
}
