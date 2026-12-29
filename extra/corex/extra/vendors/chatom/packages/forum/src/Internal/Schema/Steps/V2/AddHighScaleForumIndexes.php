<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Schema\Steps\V2;

use Chatom\Schema\Contracts\SchemaStep;
use Chatom\Schema\SpaceSchema;
use Illuminate\Database\Schema\Blueprint;
use Packman\Attributes\Internal;

/** Composite indexes covering category-filtered ranked topic feeds, rerank scans, open flag queues and search projection state. */
#[Internal]
final class AddHighScaleForumIndexes implements SchemaStep
{
    public function up(SpaceSchema $schema): void
    {
        $schema->alter('topics', static function (Blueprint $table) use ($schema): void {
            $schema->index($table, ['category_id', 'hot_rank_key', 'channel_id'], 'cat_hot_key_idx');
            $schema->index($table, ['category_id', 'top_rank_key', 'channel_id'], 'cat_top_key_idx');
            $schema->index($table, ['needs_rerank', 'channel_id'], 'rerank_chan_idx');
        });

        $schema->alter('flags', static function (Blueprint $table) use ($schema): void {
            $schema->index($table, ['resolved_at', 'created_at'], 'open_queue_idx');
        });

        $schema->alter('search_projection_state', static function (Blueprint $table) use ($schema): void {
            $schema->index($table, ['channel_id', 'destination_id'], 'chan_dest_idx');
        });
    }

    public function down(SpaceSchema $schema): void
    {
        $schema->alter('search_projection_state', static function (Blueprint $table) use ($schema): void {
            $table->dropIndex($schema->name('search_projection_state', 'chan_dest_idx'));
        });

        $schema->alter('flags', static function (Blueprint $table) use ($schema): void {
            $table->dropIndex($schema->name('flags', 'open_queue_idx'));
        });

        $schema->alter('topics', static function (Blueprint $table) use ($schema): void {
            $table->dropIndex($schema->name('topics', 'rerank_chan_idx'));
            $table->dropIndex($schema->name('topics', 'cat_top_key_idx'));
            $table->dropIndex($schema->name('topics', 'cat_hot_key_idx'));
        });
    }
}
