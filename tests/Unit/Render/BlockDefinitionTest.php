<?php

declare(strict_types=1);

namespace Tests\Unit\Render;

use Flex\Render\Blocks\Block;
use Flex\Render\Blocks\Field;
use PHPUnit\Framework\TestCase;
use stdClass;

final class BlockDefinitionTest extends TestCase
{
    public function test_template_data_follows_from_the_fields(): void
    {
        self::assertSame([
            'key' => 'studio.card',
            'schemaVersion' => 1,
            'viewContract' => 1,
            'slots' => ['main'],
            'variants' => ['default' => ['view' => 'views/default.blade.php', 'css' => []]],
            'fields' => [
                'heading' => ['type' => 'text', 'max' => 120, 'required' => true],
                'level' => ['type' => 'choice', 'values' => ['h2', 'h3'], 'default' => 'h2'],
                'note' => ['type' => 'text', 'max' => 400, 'nullable' => true],
            ],
            'publicData' => ['required' => ['heading', 'level'], 'optional' => ['note']],
        ], Block::make('studio.card')->fields(
            Field::text('heading', max: 120)->required(),
            Field::choice('level', ['h2', 'h3'])->default('h2'),
            Field::text('note', max: 400),
        )->toArray());
    }

    public function test_declared_data_overrides_the_fields_and_a_reader_replaces_them(): void
    {
        $fields = [Field::text('heading', max: 120)->required(), Field::image('photo')];

        $block = Block::make('studio.card')->data(required: ['photo', 'price'], optional: ['heading'])->fields(...$fields)->toArray();
        self::assertEquals(['required' => ['photo', 'price'], 'optional' => ['heading']], $block['publicData']);

        $block = Block::make('studio.list')->fields(...$fields)->reads(stdClass::class, as: 'item', required: ['id'])->toArray();
        self::assertSame(['reader' => stdClass::class, 'entityPrefix' => 'item', 'required' => ['id'], 'optional' => []], $block['publicData']);
    }
}
