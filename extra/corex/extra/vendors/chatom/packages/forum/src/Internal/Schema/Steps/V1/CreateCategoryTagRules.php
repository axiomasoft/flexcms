<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Schema\Steps\V1;

use Chatom\Schema\Contracts\SchemaStep;
use Chatom\Schema\SpaceSchema;
use Illuminate\Database\Schema\Blueprint;
use Packman\Attributes\Internal;

#[Internal]
final class CreateCategoryTagRules implements SchemaStep
{
    public function up(SpaceSchema $schema): void
    {
        $schema->create('category_tag_rules', static function (Blueprint $table) use ($schema): void {
            $schema->key($table);
            $schema->reference($table, 'category_id');
            $schema->reference($table, 'tag_group_id');
            $table->boolean('required')->default(false);
            $table->integer('min_count')->nullable();
            $table->integer('max_count')->nullable();
            $table->boolean('exclusive')->default(false);
            $table->integer('display_order')->default(0);
            $schema->timestamps($table);

            $schema->index($table, ['category_id'], 'category_id_idx');
            $schema->index($table, ['tag_group_id'], 'tag_group_id_idx');
            $schema->foreign($table, 'category_id', 'categories', 'category_id_fk');
            $schema->foreign($table, 'tag_group_id', 'tag_groups', 'tag_group_id_fk');
            $schema->check(
                $table,
                'bounds_check',
                '(min_count IS NULL OR min_count >= 0) AND (max_count IS NULL OR max_count >= 0) AND (min_count IS NULL OR max_count IS NULL OR max_count >= min_count)',
            );
        });
    }

    public function down(SpaceSchema $schema): void
    {
        $schema->drop('category_tag_rules');
    }
}
