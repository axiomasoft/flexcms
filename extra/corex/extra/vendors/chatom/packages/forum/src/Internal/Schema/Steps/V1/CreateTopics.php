<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Schema\Steps\V1;

use Chatom\Schema\Contracts\SchemaStep;
use Chatom\Schema\SpaceSchema;
use Illuminate\Database\Schema\Blueprint;
use Packman\Attributes\Internal;

/**
 * Topic row of a forum channel (1:1, keyed by channel_id). Rank keys are fixed-width strings ordered like the scores;
 * the default is the literal rank key of 0 (copied here, not read from ForumRankKey, so the step never changes).
 */
#[Internal]
final class CreateTopics implements SchemaStep
{
    private const string ZERO_RANK_KEY = '100000000000.00000000';

    public function up(SpaceSchema $schema): void
    {
        $schema->create('topics', static function (Blueprint $table) use ($schema): void {
            $schema->reference($table, 'channel_id');
            $table->primary(['channel_id']);
            $table->string('slug');
            $schema->reference($table, 'first_message_id', nullable: true);
            $schema->reference($table, 'accepted_message_id', nullable: true);
            $schema->time($table, 'accepted_at');
            $schema->actor($table, 'accepted_by_member', nullable: true);
            $table->string('forum_mode', 32)->default('flat');
            $table->string('sort_mode', 32)->nullable();
            $schema->counter($table, 'view_count', 0);
            $schema->time($table, 'pinned_at');
            $schema->time($table, 'closed_at');
            $schema->reference($table, 'category_id', nullable: true);
            $table->double('hot_score')->default(0);
            $table->double('top_score')->default(0);
            $table->char('hot_rank_key', 21)->default(self::ZERO_RANK_KEY);
            $table->char('top_rank_key', 21)->default(self::ZERO_RANK_KEY);
            $table->boolean('needs_rerank')->default(false);
            $schema->time($table, 'score_updated_at');
            $table->json('seo_meta')->nullable();
            $schema->timestamps($table);

            $schema->unique($table, ['slug'], 'slug_unique');
            $schema->index($table, ['hot_score', 'channel_id'], 'hot_idx');
            $schema->index($table, ['top_score', 'channel_id'], 'top_idx');
            $schema->index($table, ['hot_rank_key', 'channel_id'], 'hot_key_idx');
            $schema->index($table, ['top_rank_key', 'channel_id'], 'top_key_idx');
            $schema->index($table, ['needs_rerank'], 'needs_rerank_idx');
            $schema->index($table, ['category_id'], 'category_id_idx');
            $schema->index($table, ['first_message_id'], 'first_message_id_idx');
            $schema->index($table, ['accepted_message_id'], 'accepted_message_id_idx');
            $schema->foreign($table, 'channel_id', 'channels', 'channel_id_fk');
            $schema->foreign($table, 'first_message_id', 'messages', 'first_message_id_fk', 'set null');
            $schema->foreign($table, 'accepted_message_id', 'messages', 'accepted_message_id_fk', 'set null');
            $schema->foreign($table, 'category_id', 'categories', 'category_id_fk', 'set null');
            $schema->checkIn($table, 'forum_mode', ['flat', 'flat_with_reply_refs']);
        });
    }

    public function down(SpaceSchema $schema): void
    {
        $schema->drop('topics');
    }
}
